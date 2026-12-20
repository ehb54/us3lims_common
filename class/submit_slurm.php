<?php
/* Submit Slurm jobs through SSH and SCP, including co-located clusters. */
require_once $class_dir . 'jobsubmit.php';
require_once $class_dir . 'remote_exec.php';
require_once $class_dir . 'db_connection_pool.php';
require_once __DIR__ . '/us3_unit_of_work.php';
include_once $class_dir . 'priority.php';
include_once __DIR__ . '/dispatch_contract.php';

function elog2( $msg )
{
   ## Path comes from $elog2_path in global_config.php.
   global $elog2_path;
   $path = isset( $elog2_path ) ? $elog2_path : '/home/us3/lims/etc/elog2.txt';
   error_log( "$msg\n", 3, $path );
}

elog2( "submit_slurm start" );

class submit_slurm extends jobsubmit
{
   ## Where every deployment puts the monitor, and the interpreter the sudoers
   ## rule names. Both overridable from global_config.php; see the accessors.
   const MONITOR_SCRIPT   = '/home/us3/lims/bin/jobmonitor/jobmonitor.php';
   const MONITOR_SUDO_PHP = '/usr/bin/php';

   ## Set by stage_files() when staging fails, so submit() can persist a
   ## specific reason rather than a generic "submission aborted".
   protected $stage_error = '';

   ## Why stage_files() failed, as a code: plan_rejected, staging_rejected or unreachable.
   protected $stage_code = '';

   ## What the last submit() did, and sbatch's failure text; see submission_result().
   protected $submissionResult = null;
   protected $submitError = '';
   protected $breakerNotice = '';

   ## Set alongside $stage_error by stageFailure(), so submit()'s call to
   ## markAutoflowSubmitFailed() can tell admin about a breaker trip hit
   ## during staging the same way it does for one hit during sbatch:
   ## staging's own mkdir/scp results carry 'breaker_just_tripped' exactly
   ## like sbatch's result does, so a real outage caught at staging (remote
   ## sshd down) still reaches the admin.
   protected $stage_breaker_just_tripped = false;

   ## Captured by write_slurm_script() for observe_runtime_advisory(), which
   ## submit() calls later, after sbatch and update_db() have both succeeded.
   protected $advisoryPlan = null;

   ## Dispatch worker state: the frozen plan to stage, whether the last staging
   ## failure was a transport fault, the last sbatch outcome, and a failure
   ## report held back until the worker settles the request.
   protected $frozenPlan = null;
   protected $stage_transient = false;
   protected $submitOutcome = null;
   protected $deferFailure = false;
   ## Set while the dispatch worker reports a pool request's failure, whatever stage it failed at.
   protected $reportingDispatchFailure = false;
   protected $deferredFailure = null;
   ## The attempt token sbatch carries in --comment, and whether scontrol
   ## showed it back unchanged (null when not checked).
   protected $dispatchToken = '';
   protected $commentKept = null;

   /**
    * What the last submit() did: the dispatch outcome (certainty, retryable, reason, job_id), whether an
    * accepted job was also recorded and is monitored (tracked), and the failure text (detail), which is for
    * administrators: it can name logins, paths and cluster output.
    * reason is accepted, a dispatch_outcome_from_sbatch_result() code, or why sbatch never ran: no_data,
    * configuration, plan_rejected, staging_rejected, unreachable or not_submitted.
    */
   public function submission_result()
   {
      $result = $this->submissionResult ?? $this->make_result( SUBMIT_NOT_ACCEPTED, 'not_submitted' );
      if ( $this->breakerNotice !== '' )
         $result[ 'detail' ] = ltrim( "{$result[ 'detail' ]}; {$this->breakerNotice}", '; ' );
      return $result;
   }

   private function make_result( $certainty, $reason, $detail = '', $retryable = false )
   {
      return array( 'certainty' => $certainty, 'retryable' => $retryable, 'reason' => $reason, 'job_id' => '',
                    'tracked' => false, 'detail' => (string) $detail );
   }

   ## One instance submits a batch, so nothing of a request may carry over to the next.
   public function clear()
   {
      parent::clear();
      $this->reset_submission();
   }

   private function reset_submission()
   {
      $this->submissionResult = null;
      $this->submitOutcome    = null;
      $this->submitError      = '';
      $this->breakerNotice    = '';
      $this->stage_error      = '';
      $this->stage_code       = '';
      $this->stage_transient  = false;
   }

   ## Top-level: stage files then submit; submission_result() says what happened.
   public function submit()
   {
      $this->reset_submission();
      if ( ! isset( $this->data[ 'job' ][ 'cluster_shortname' ] ) )
      {
         $this->message[] = "ERROR: data profile is not defined. Return to Queue Setup.\n";
         $this->submissionResult = $this->make_result( SUBMIT_NOT_ACCEPTED, 'no_data', 'data profile is not defined' );
         return;
      }

      ## Until proven otherwise: an exception not caught below can come after sbatch ran.
      $this->submissionResult = $this->make_result( SUBMIT_UNKNOWN, 'result_lost' );
      $savedir = getcwd();
      try
      {
         chdir( $this->data[ 'job' ][ 'directory' ] );
         $cluster = $this->execution_cluster();
         if ( ! isset( $this->grid[ $cluster ] ) ) {
            $causes = $this->config_errors[ $cluster ] ?? $this->config_errors[ '' ] ?? [];
            $detail = $causes ? ': ' . implode( '; ', $causes ) : '';
            throw new InvalidArgumentException( "cluster $cluster is not configured" . $detail );
         }
         $this->require_request_column();

         $logged = count( $this->message );
         if ( ! $this->stage_files() ) {
            ## Persist staging failure for autoflow requests.
            ## A refused plan says why only in the messages.
            $errors = $this->stage_code !== 'plan_rejected' ? array()
                    : preg_replace( '/^ERROR:\s*/', '', preg_grep( '/^ERROR:/', array_slice( $this->message, $logged ) ) );
            $this->message[] = "ERROR: stage_files failed - submission aborted";
            $reason = $this->stage_error !== '' ? $this->stage_error : 'staging failed';
            $this->submissionResult = $this->make_result( SUBMIT_NOT_ACCEPTED,
               $this->stage_code !== '' ? $this->stage_code : 'staging_rejected',
               implode( ': ', array_merge( array( $reason ), $errors ) ), $this->stage_transient );
            $this->markAutoflowSubmitFailed( $reason,
               'staging', $this->stage_breaker_just_tripped, $this->stage_breaker_just_tripped );
            return;
         }

         $this->submit_job();
         $this->submissionResult = $this->submitOutcome + array( 'tracked' => false, 'detail' => $this->submitError );

         ## Only write DB records and launch jobmonitor if we have a valid Slurm job ID.
         ## A missing ID means sbatch failed; the error is already in $this->message.
         if ( ! empty( $this->data[ 'eprfile' ] ) ) {
            ## Report success only after recording the job and launching its monitor.
            if ( $this->update_db() )
            {
               $this->submissionResult[ 'tracked' ] = true;
               ## Only now: the job is submitted and recorded. Advisory only,
               ## off unless global_config.php turns it on, cannot throw, and
               ## cannot change what was already submitted above.
               if ( $this->advisoryPlan !== null )
               {
                  $this->observe_runtime_advisory(
                     $this->advisoryPlan[ 'cluster' ],
                     $this->advisoryPlan[ 'requestID' ],
                     $this->advisoryPlan[ 'plan' ],
                     $this->advisoryPlan[ 'walltime' ],
                     $this->advisoryPlan[ 'wallmins' ],
                     (string) ( $this->data[ 'eprfile' ] ?? '' )
                  );
               }
               $this->message[] = "submit complete";
            }
            else
               $this->submissionResult[ 'detail' ] = $this->tracking_failure();
         } else {
            $this->message[] = "ERROR: submit_job failed — no valid Slurm job ID; DB not updated";
         }
      }
      catch ( InvalidArgumentException | UnexpectedValueException $error )
      {
         ## Accepted as soon as sbatch said so, even when a later step of submit_job() threw.
         $job_id = (string) ( $this->data[ 'eprfile' ] ?? '' );
         if ( $job_id === '' && $this->submitOutcome !== null && $this->submitOutcome[ 'certainty' ] === SUBMIT_ACCEPTED )
            $job_id = (string) $this->submitOutcome[ 'job_id' ];
         if ( $job_id === '' )
         {
            $this->message[] = "ERROR: submission configuration invalid: " . $error->getMessage();
            $detail = $error->getMessage();
            ## Raised before sbatch ran: nothing was submitted.
            if ( $this->submitOutcome === null )
               $this->submissionResult = $this->make_result( SUBMIT_NOT_ACCEPTED, 'configuration', $detail );
            $this->markAutoflowSubmitFailed( $detail, 'configuration' );
         }
         else
         {
            $this->message[] = "WARNING: job $job_id was accepted, but submission"
                             . " setup failed: " . $error->getMessage();
            $this->submissionResult = array( 'certainty' => SUBMIT_ACCEPTED, 'retryable' => false, 'reason' => 'accepted',
               'job_id' => $job_id, 'tracked' => false, 'detail' => 'submission setup failed: ' . $error->getMessage() );
         }
      }
      finally
      {
         chdir( $savedir );
      }
   }

   /**
    * Dispatch worker, first half: stage the frozen $plan at its cluster
    * without submitting. Failure reports are held for report_deferred_failure().
    * Returns array( ok, transient, reason ).
    */
   public function stage_planned( array $plan )
   {
      $this->deferFailure = true;
      $this->deferredFailure = null;
      $this->frozenPlan = $plan;
      $this->stage_error = '';
      $this->stage_transient = false;
      $this->stage_breaker_just_tripped = false;
      $this->set_metascheduler_cluster_executing( $plan[ 'cluster' ] );

      $savedir = getcwd();
      try
      {
         chdir( $this->data[ 'job' ][ 'directory' ] );
         $this->require_request_column();
         $envelope = $this->finalize_envelope( $plan[ 'cluster' ] );
         if ( $envelope[ 'error' ] !== '' )
         {
            $this->markAutoflowSubmitFailed( $envelope[ 'error' ], 'staging', true );
            ## A failure on this server, before the member is contacted.
            return array( 'ok' => false, 'transient' => true, 'reason' => $envelope[ 'error' ], 'code' => 'local_failure' );
         }
         if ( $this->stage_files() )
            return array( 'ok' => true, 'transient' => false, 'reason' => '', 'artifact' => $envelope[ 'checksum' ] );
         $reason = $this->stage_error !== '' ? $this->stage_error : 'staging failed';
         $this->markAutoflowSubmitFailed( $reason, 'staging', $this->stage_transient, $this->stage_breaker_just_tripped );
         return array( 'ok' => false, 'transient' => $this->stage_transient, 'reason' => $reason,
                       'code' => $this->stage_transient ? 'unreachable' : 'staging_rejected' );
      }
      catch ( InvalidArgumentException | UnexpectedValueException $error )
      {
         $this->markAutoflowSubmitFailed( $error->getMessage(), 'configuration' );
         return array( 'ok' => false, 'transient' => false,
                       'reason' => 'submission configuration invalid: ' . $error->getMessage() );
      }
      finally
      {
         chdir( $savedir );
      }
   }

   /**
    * Make the request's execution envelope name the selected $cluster: the XML's
    * cluster element and UDP callback route, inside the input archive that is
    * staged, and in the stored HPCAnalysisRequest XML, so a destination chosen
    * after intake is the one the analysis reports to. The received XML in the
    * submission directory stays as it was, so every attempt starts from the
    * same verified input; scientific inputs are not touched. The archive is
    * rebuilt as a copy and renamed into place. Returns array( checksum, error ):
    * the finalized XML's sha256 ('' when there is no request XML, as for a
    * test double), or the failure.
    */
   protected function finalize_envelope( $cluster )
   {
      $fail = function ( $error ) { return array( 'checksum' => '', 'error' => $error ); };
      if ( $this->xmlfile === '' || ! is_file( $this->xmlfile ) )
         return $fail( '' );
      $cfg = $this->grid[ $cluster ];
      $doc = new DOMDocument();
      if ( ! @$doc->load( $this->xmlfile ) )
         return $fail( "the request XML {$this->xmlfile} could not be read" );
      $node = $doc->getElementsByTagName( 'cluster' )->item( 0 );
      $udp  = $doc->getElementsByTagName( 'udp' )->item( 0 );
      if ( ! $node || ! $udp )
         return $fail( "the request XML {$this->xmlfile} has no cluster or udp element" );
      $node->setAttribute( 'name', (string) $cfg[ 'name' ] );
      $node->setAttribute( 'shortname', (string) $cluster );
      $node->setAttribute( 'queue', (string) ( $cfg[ 'queue' ] ?? $node->getAttribute( 'queue' ) ) );
      $udp->setAttribute( 'server', self::callback_server( $cluster, $udp->getAttribute( 'server' ) ) );
      $xml = $doc->saveXML();

      $tar = $this->tarfile();
      if ( is_file( $tar ) )
      {
         $tmp = sys_get_temp_dir() . '/us3-envelope-' . bin2hex( random_bytes( 6 ) );
         $copy = "$tar.envelope";
         $ok = @mkdir( $tmp, 0700 ) && file_put_contents( "$tmp/{$this->xmlfile}", $xml ) === strlen( $xml )
               && @copy( $tar, $copy );
         if ( $ok )
         {
            $member = escapeshellarg( $this->xmlfile );
            exec( '/bin/tar --delete -f ' . escapeshellarg( $copy ) . " $member 2>&1 && /bin/tar -rf "
                  . escapeshellarg( $copy ) . ' -C ' . escapeshellarg( $tmp ) . " $member 2>&1", $out, $status );
            $ok = $status === 0 && @rename( $copy, $tar );
         }
         @unlink( "$tmp/{$this->xmlfile}" );
         @rmdir( $tmp );
         @unlink( $copy );
         if ( ! $ok )
            return $fail( "the input archive $tar could not be updated for $cluster" );
      }

      if ( ! $this->store_request_xml( $xml, (string) $cfg[ 'name' ] ) )
         return $fail( 'the stored request XML could not be updated' );
      return array( 'checksum' => hash( 'sha256', $xml ), 'error' => '' );
   }

   ## The UDP address a destination reports progress to: the instance's
   ## external address for a "-local" cluster when one is configured.
   public static function callback_server( $cluster, $current )
   {
      $ip = $GLOBALS[ 'ipaddr' ] ?? $current;
      $ext = $GLOBALS[ 'ipa_ext' ] ?? '';
      return preg_match( '/-local/', (string) $cluster ) && $ext !== '' ? $ext : ( $ip !== '' ? $ip : $current );
   }

   protected function store_request_xml( $xml, $cluster_name )
   {
      global $dbusername, $dbpasswd, $dbhost, $dbname;
      $pool = db_connection_pool::shared();
      $link = $pool->checkout( $dbhost, $dbusername, $dbpasswd, $dbname );
      if ( ! $link )
         return false;
      try
      {
         $stmt = mysqli_prepare( $link, 'UPDATE HPCAnalysisRequest SET requestXMLfile = ?, clusterName = ?
                                         WHERE HPCAnalysisRequestID = ?' );
         $id = (int) $this->data[ 'job' ][ 'requestID' ];
         mysqli_stmt_bind_param( $stmt, 'ssi', $xml, $cluster_name, $id );
         $ok = mysqli_stmt_execute( $stmt );
         mysqli_stmt_close( $stmt );
         return $ok;
      }
      catch ( mysqli_sql_exception $e )
      {
         return false;
      }
      finally
      {
         $pool->release( $link );
      }
   }

   /**
    * Dispatch worker, second half: run sbatch for the staged plan, called only
    * by the process that won the submission gate. Tracking is written by
    * track_accepted() after the worker has stored the receipt. Returns the
    * dispatch_outcome_from_sbatch_result() outcome, with comment_kept.
    */
   public function submit_staged( $token = '' )
   {
      $savedir = getcwd();
      $this->submitOutcome = null;
      $this->dispatchToken = preg_match( '/^[0-9a-f]{32}$/', (string) $token ) ? (string) $token : '';
      $this->commentKept = null;
      try
      {
         chdir( $this->data[ 'job' ][ 'directory' ] );
         $this->submit_job();
      }
      catch ( InvalidArgumentException | UnexpectedValueException $error )
      {
         ## Raised before sbatch ran (its timeout setting): nothing was submitted.
         if ( $this->submitOutcome === null )
         {
            $this->markAutoflowSubmitFailed( $error->getMessage(), 'configuration' );
            return array( 'certainty' => SUBMIT_NOT_ACCEPTED, 'retryable' => false, 'job_id' => '',
                          'reason' => 'submission configuration invalid: ' . $error->getMessage() );
         }
      }
      finally
      {
         chdir( $savedir );
      }
      return $this->submitOutcome + array( 'comment_kept' => $this->commentKept );
   }

   /**
    * Write instance and global tracking for an accepted job and attach its
    * monitor. Safe to repeat: rows already present are kept and the monitor's
    * own per-job lock refuses a second copy. $plan renders the job script when
    * this process did not stage it (receipt recovery), in the directory the job was staged in,
    * which the plan carries (candidate_plan()) or, for a plan made before plans carried it, the
    * staged script names (staged_job_directory()); never one worked out again. Returns update_db().
    */
   public function track_accepted( $job_id, $plan = null, ?array $host_clusters = null )
   {
      if ( $plan !== null )
         $this->set_metascheduler_cluster_executing( $plan[ 'cluster' ] );
      $this->data[ 'eprfile' ] = (string) $job_id;
      $savedir = getcwd();
      try
      {
         ## The job already runs there: a member the instance hides or the host marks inactive is still tracked.
         $cluster = $this->execution_cluster();
         if ( ! isset( $this->grid[ $cluster ] ) && is_array( $host_clusters[ $cluster ] ?? null )
              && ! isset( $host_clusters[ $cluster ][ 'clusters' ] ) )
            $this->grid[ $cluster ] = $host_clusters[ $cluster ];
         chdir( $this->data[ 'job' ][ 'directory' ] );
         if ( empty( $this->data[ 'jobfile' ] ) && $plan !== null )
         {
            if ( ! isset( $this->grid[ $cluster ] ) )
               throw new UnexpectedValueException( "cluster $cluster is not in global_config.php's \$cluster_details" );
            $requestID = $this->data[ 'job' ][ 'requestID' ];
            $workdir   = self::plan_job_directory( $plan );
            if ( $workdir === '' )
            {
               $workdir = $this->staged_job_directory( $requestID );
            }
            $this->write_slurm_script( $cluster, $requestID, $workdir, $this->tarfile(), $plan );
         }
         return $this->update_db();
      }
      catch ( InvalidArgumentException | UnexpectedValueException $error )
      {
         $this->message[] = "WARNING: job $job_id was accepted, but tracking setup failed: " . $error->getMessage();
         return false;
      }
      finally
      {
         chdir( $savedir );
      }
   }

   /** Why the last tracking failed, as its WARNING says, for the dispatch request's reason; '' when none was given. */
   public function tracking_failure()
   {
      foreach ( array_reverse( $this->message ) as $line )
         if ( strpos( $line, 'WARNING: ' ) === 0 )
            return substr( $line, strlen( 'WARNING: ' ) );
      return '';
   }

   /**
    * The runtime advisory for a job the worker just moved to MONITORED, which happens once
    * per request. Run there, not in track_accepted(): that can repeat, and a fatal in the
    * advisory would then keep the request from ever being monitored.
    */
   public function observe_accepted( $job_id )
   {
      if ( $this->advisoryPlan === null )
         return null;
      return $this->observe_runtime_advisory(
         $this->advisoryPlan[ 'cluster' ],
         $this->advisoryPlan[ 'requestID' ],
         $this->advisoryPlan[ 'plan' ],
         $this->advisoryPlan[ 'walltime' ],
         $this->advisoryPlan[ 'wallmins' ],
         (string) $job_id );
   }

   ## The --comment value carrying a dispatch attempt token; no personal data.
   public static function dispatch_comment( $token )
   {
      return 'us3-dispatch-' . $token;
   }

   ## Run the failure handling held back during dispatch, once the worker settles
   ## the request as failed; $reason covers a failure decided before staging.
   public function report_deferred_failure( $reason = null )
   {
      $args = $this->deferredFailure !== null ? $this->deferredFailure
            : ( $reason !== null ? array( $reason, 'dispatch' ) : null );
      $this->deferFailure = false;
      $this->deferredFailure = null;
      $this->reportingDispatchFailure = true;
      if ( $args !== null )
         call_user_func_array( array( $this, 'markAutoflowSubmitFailed' ), $args );
      $this->reportingDispatchFailure = false;
   }

   /**
    * Create the remote directory, write the script and copy the input files.
    * Staging operations are idempotent and may retry transport faults.
    * Return false on failure; the caller persists the error.
    */
   public function stage_files()
   {
      ## Per job: a trip seen by an earlier job of the same batch is not this one's.
      $this->stage_breaker_just_tripped = false;
      $this->stage_code = 'plan_rejected';
      $cluster   = $this->execution_cluster();
      $requestID = $this->data[ 'job' ][ 'requestID' ];
      $login     = $this->remote( $cluster )->login();
      $workdir   = $this->job_directory( $cluster, $requestID );
      $tarfile   = $this->tarfile();

      $this->message[] = "stage_files: cluster=$cluster login=$login workdir=$workdir";

      ## Without the submitting host, a remote job would share its directory with another LIMS
      ## host's job of the same instance name and request number (ultrascan-tickets#1422).
      if ( ! $this->is_local_entry( $cluster ) && $this->submit_host() === '' ) {
         $site = (string) ( $GLOBALS[ 'org_site' ] ?? '' );
         $this->message[] = "stage_files: no submitting host: the instance's \$org_site ('$site') has no host name"
                          . " before its first '/', so this job's directory under the cluster's shared workdir"
                          . " can't be told apart from another LIMS host's; set \$org_site in the instance's config.php";
         $this->stage_error = 'work directory refused';
         return false;
      }

      ## The work directory and input name reach the cluster's shell and the job script unquoted.
      if ( ! preg_match( '#^[A-Za-z0-9._/-]+\z#', "$workdir/$tarfile" ) ) {
         $this->message[] = "stage_files: work directory or input name '$workdir/$tarfile' has characters other than"
                          . " letters, digits, '.', '_', '-' and '/'; check the cluster's workdir and the instance's database and host names";
         $this->stage_error = 'work directory refused';
         return false;
      }

      ## Generate (and check) the slurm script locally before touching the cluster
      $slufile = $this->write_slurm_script( $cluster, $requestID, $workdir, $tarfile, $this->frozenPlan );
      if ( $slufile === false ) {
         ## The specific reason is already in message[]; this is the
         ## autoflow failure category.
         $this->stage_error = 'resource plan rejected';
         return false;
      }

      ## Create the working directory on the submithost
      $mk = $this->ssh( $cluster, "/bin/mkdir -p $workdir", [ 'label' => 'stage:mkdir' ] );
      if ( ! $mk[ 'ok' ] ) {
         $this->stage_error = $this->stageFailure( 'mkdir', $workdir, $mk );
         return false;
      }

      ## Copy input tar and slurm script to the working directory.
      $cp = $this->scp( $cluster, [ $tarfile, $slufile ], $workdir, [ 'label' => 'stage:copy' ] );
      if ( ! $cp[ 'ok' ] ) {
         $this->stage_error = $this->stageFailure( 'copy', "$tarfile $slufile", $cp );
      }

      return $cp[ 'ok' ];
   }

   /** Describe whether staging failed through transport loss or remote rejection. */
   private function stageFailure( $step, $subject, $res )
   {
      $infra  = remote_exec_infra_fault( $res );
      $detail = $res[ 'stderr' ] !== '' ? $res[ 'stderr' ] : $res[ 'text' ];
      $this->stage_transient = $infra;
      $this->stage_code = $infra ? 'unreachable' : 'staging_rejected';

      $msg = $infra
           ? "cluster unreachable during staging ($step): {$res['class']} after {$res['attempts']} attempt(s): $detail"
           : "staging $step rejected by cluster: $detail";

      $this->message[] = "ERROR: stage_files: $msg [$subject]";
      elog2( "stage_files: $msg [$subject]" );

      $this->stage_breaker_just_tripped = ! empty( $res[ 'breaker_just_tripped' ] );

      return $msg;
   }

   ## Generate the Slurm batch script and write it to disk; return filename
   ## Write the job script from a frozen candidate plan. Without $plan the
   ## selected cluster's plan is built here, with the request's priority.
   public function write_slurm_script( $cluster, $requestID, $workdir, $tarfile, $plan = null )
   {
      elog2( "write_slurm_script: cluster=$cluster queue=" . $this->grid[ $cluster ][ 'queue' ] );

      if ( $plan === null )
      {
         ## Do not recompute any of the plan's quantities here.
         if ( $this->resource_plan() === false )
         {
            return false;
         }
         $plan = $this->candidate_plan( $cluster, [ 'priority_directive' => priority_nice_string() ] );
      }
      if ( empty( $plan[ 'ok' ] ) && ( $plan[ 'error_kind' ] ?? '' ) === 'configuration' )
      {
         ## The catch adds its own "ERROR:"; one is enough.
         throw new UnexpectedValueException( preg_replace( '/^ERROR:\s*/', '', (string) $plan[ 'error' ] ) );
      }
      if ( empty( $plan[ 'ok' ] ) )
      {
         $this->message[] = $plan[ 'error' ] ?? "ERROR: no valid plan for cluster $cluster";
         return false;
      }
      if ( $plan[ 'cluster' ] !== $cluster || $plan[ 'hash' ] !== self::plan_hash( $plan ) )
      {
         $this->message[] = "ERROR: the plan for cluster $cluster changed after it was frozen";
         return false;
      }

      $cfg         = $this->grid[ $cluster ];
      $mgroupcount = $plan[ 'resolved_groups' ];
      $ranks       = $plan[ 'total_tasks' ];
      $walltime    = $plan[ 'walltime' ];
      $wallmins    = $plan[ 'walltime_minutes' ];

      foreach ( $plan[ 'adjustments' ] as $note )
      {
         if ( ! in_array( $note, $this->message, true ) )
            $this->message[] = $note;
      }

      ## Captured for observe_runtime_advisory(), called from submit() and
      ## observe_accepted() only after the job was accepted and update_db() has
      ## succeeded: not here, where a
      ## fatal downstream of this point (an unread artifact, an oversized
      ## edit file) would abort a submission the advisory had no business
      ## being able to touch.
      $this->advisoryPlan = array(
         'cluster'    => $cluster,
         'requestID'  => $requestID,
         'plan'       => $plan,
         'walltime'   => $walltime,
         'wallmins'   => $wallmins,
      );

      ## Build environment setup lines from config
      $env_lines = $this->buildEnvLines( $cfg );

      $priority_nice = $plan[ 'priority_directive' ];
      if ( strlen( $priority_nice ) )
      {
         $this->message[] = "Priority set " . str_replace( "\n", "; ", $priority_nice );
      }

      ## ibrun reads SLURM_NTASKS; mpirun and srun receive an explicit rank count.
      $launcher = $plan[ 'launcher' ];

      ## OMPI_MCA_btl is OpenMPI-specific; suppress for srun/ibrun launchers
      $ompi_mca = ( $launcher === 'mpirun' )
         ? "export OMPI_MCA_btl=vader,self,tcp\n"
         : "";

      ## Build the mpirun / srun / ibrun invocation line
      if ( $launcher === 'ibrun' ) {
         ## ibrun: task count comes from SLURM_NTASKS (#SBATCH -n), no -n flag
         $launch_cmd = "ibrun us_mpi_analysis -walltime $wallmins"
                     . " -mgroupcount $mgroupcount $tarfile";
      } elseif ( $launcher === 'srun' ) {
         ## srun: task count also from SLURM env, but explicit -n is harmless and clear
         $launch_cmd = "srun -n $ranks us_mpi_analysis -walltime $wallmins"
                     . " -mgroupcount $mgroupcount $tarfile";
      } else {
         ## mpirun: explicit -n required
         $launch_cmd = "mpirun -n $ranks us_mpi_analysis -walltime $wallmins"
                     . " -mgroupcount $mgroupcount $tarfile";
      }

      $script =
         "#!/bin/bash\n"
         . implode( "\n", self::plan_directives( $plan, $requestID, $workdir ) ) . "\n"
         . $env_lines
         . "export UCX_LOG_LEVEL=error\n"
         . $ompi_mca
         . "export QT_LOGGING_RULES='*.debug=true'\n\n"
         . "cd $workdir\n\n"
         . "$launch_cmd\n";

      ## Held for update_db(), which writes it to HPCAnalysisResult.jobfile.
      $this->data[ 'jobfile' ] = $script;

      $filename = "us3.slurm";
      file_put_contents( $filename, $script );
      return $filename;
   }

   ## SSH sbatch --parsable exactly once and capture the Slurm job ID.
   ##
   ## sbatch is not idempotent. If SSH drops after Slurm accepted the job but
   ## before the reply reaches LIMS, a second sbatch can create a duplicate.
   ## Without a durable scheduler-side receipt there is no safe automatic
   ## retry, so an uncertain outcome is surfaced for operator reconciliation.
   ## Sets $this->data['eprfile'] only when that one call returns a valid ID.
   public function submit_job()
   {
      date_default_timezone_set( "America/Chicago" );

      $cluster   = $this->execution_cluster();
      $requestID = $this->data[ 'job' ][ 'requestID' ];
      $workdir   = $this->job_directory( $cluster, $requestID );

      $submitResult = $this->attemptSubmit( $cluster, $workdir );
      $this->submitOutcome = $submitResult[ 'outcome' ];
      $this->submitError   = $submitResult[ 'error' ];

      if ( ! $submitResult[ 'submit_ok' ] ) {
         $this->data[ 'eprfile' ] = '';
         $this->message[] = "ERROR: job submission failed after " . $submitResult[ 'attempt' ]
                           . " attempt(s): " . $submitResult[ 'error' ];
         elog2( "submit_job: FAILED after " . $submitResult[ 'attempt' ] . " attempts: " . $submitResult[ 'error' ] );
         ## A lost reply is not an outage: the job may be running, so the admin hears of it like any failure.
         $lost = ( $submitResult[ 'outcome' ][ 'certainty' ] ?? '' ) === SUBMIT_UNKNOWN;
         $this->markAutoflowSubmitFailed( $submitResult[ 'error' ], 'sbatch', $submitResult[ 'infra_failure' ] && ! $lost,
                                           $submitResult[ 'breaker_just_tripped' ] && ! $lost );
         return;
      }

      $slurm_job_id = $submitResult[ 'job_id' ];

      ## Best-effort scontrol check; does not gate submission (see below).
      $this->confirmSlurmJob( $cluster, $slurm_job_id );

      $this->data[ 'eprfile' ] = $slurm_job_id;
      elog2( "submit_job: slurm_job_id=$slurm_job_id confirmed after " . $submitResult[ 'attempt' ] . " attempt(s)" );
   }

   ## Run sbatch via SSH and validate its result. Retried only when it
   ## provably never started (the begin marker never came back) or when its
   ## own final line says it never reached the controller at all (a pre-send
   ## connect failure -- see remote_exec::is_scheduler_rejection()). Every
   ## other definite verdict (an explicit rejection reason, or sbatch's own
   ## busy/EAGAIN give-up) is reported without a retry of ours: sbatch itself
   ## already tried for its full internal budget before printing a busy
   ## verdict, and a real rejection reason does not change on retry. Once it
   ## has begun and the controller's answer was merely lost, a retry could
   ## create a duplicate of a job Slurm already accepted, so that case is
   ## left to fail with an "outcome unknown" message instead.
   private function attemptSubmit( $cluster, $workdir )
   {
      $retries = (int) ( $this->grid[ $cluster ][ 'submit_retries' ]
                         ?? $GLOBALS[ 'global_sbatch_submit_retries' ] ?? 3 );
      $wait    = (int) ( $this->grid[ $cluster ][ 'submit_retry_wait' ]
                         ?? $GLOBALS[ 'global_sbatch_submit_retry_wait_seconds' ] ?? 5 );

      ## The breaker's trip can happen on any attempt in this loop, not
      ## necessarily the last one -- sbatch's own retry budget (3) matches
      ## the breaker's trip threshold (3) in the common case, so the trip
      ## lands on attempt 3 while a 4th, final attempt (which always runs
      ## for real, see below) then overwrites $result with its own,
      ## untripped outcome. Accumulated across every attempt instead of
      ## read off $result alone, so the admin mail this is for doesn't
      ## silently depend on which attempt happened to be last.
      $breakerJustTripped = false;

      for ( $attempt = 1; ; $attempt++ )
      {
         ## The last attempt this submission will ever make bypasses the
         ## breaker's open-gate check (still recording bookkeeping either
         ## way -- see sbatchOnce()): without this, a breaker that opened
         ## on this same submission's own earlier failures guarantees the
         ## last attempt is refused outright with no real attempt at all,
         ## turning a short, already-recovering outage into a hard failure
         ## for no reason -- confirmed for real against a 90s outage, where
         ## sbatch's own retry budget (3) exactly matches the breaker's
         ## trip threshold (3), so the breaker always opens by this
         ## submission's 3rd failure and always refuses its 4th. A real
         ## attempt can still fail the normal way; this only stops a stale
         ## gate decision from being the reason the last one never tried.
         $result = $this->sbatchOnce( $cluster, $workdir, $attempt, $attempt > $retries );

         if ( $result[ 'ok' ] ) {
            return array( 'submit_ok' => true, 'job_id' => $result[ 'job_id' ], 'error' => '', 'attempt' => $attempt,
                          'outcome' => dispatch_outcome_from_sbatch_result( $result ) );
         }

         $breakerJustTripped = $breakerJustTripped || ! empty( $result[ 'breaker_just_tripped' ] );

         $unreachable      = ( $result[ 'class' ] ?? '' ) === remote_exec::UNREACHABLE;
         $never_started    = $unreachable && empty( $result[ 'began' ] );
         $connect_failure  = ! empty( $result[ 'connect_failure' ] );
         $retryable        = $never_started || $connect_failure;

         if ( ! $retryable || $attempt > $retries ) {
            break;
         }

         ## Still wait before the forced, always-real last attempt above:
         ## the wait gives a transient outage time to recover before that
         ## attempt fires. Against a ~90s outage (stops 25s before
         ## submission, recovers at +91s), skipping this wait lands the
         ## forced 4th attempt at +68s, before recovery, failing with no job
         ## ever created; waiting the full schedule lands it at +87-88s,
         ## after recovery, succeeding, matching 4.2.0. The forced attempt
         ## always runs for real either way; only its timing changes.
         $this->pause( $wait );
         $wait *= 2;
      }

      ## Checked ahead of $never_started: a breaker-open
      ## refusal is itself always "never started" (attempt() short-circuits
      ## before the command runs at all), which otherwise swallows the
      ## genuine connect failures that opened the breaker in the first
      ## place -- the operator saw "sbatch never started" with no mention
      ## that this cluster could not be reached, when that is exactly why.
      $breaker_open = ! empty( $result[ 'breaker_open' ] );

      $error = $breaker_open
             ? $result[ 'error' ] . "; sbatch could not reach the controller, so nothing was submitted"
             : ( $never_started
               ? $result[ 'error' ] . "; sbatch never started, so nothing was submitted"
               : ( $connect_failure
                 ? $result[ 'error' ] . "; sbatch could not reach the controller, so nothing was submitted"
                 : ( ! empty( $result[ 'definite_rejection' ] )
                   ? $result[ 'error' ] . "; the controller rejected the job outright, so nothing was submitted"
                   : ( ! empty( $result[ 'busy' ] )
                     ? $result[ 'error' ] . "; cluster busy or queue full, so nothing was submitted"
                     : $result[ 'error' ] . "; sbatch started but its result was lost, so the submission"
                       . " outcome is unknown: reconcile on the cluster before resubmitting" ) ) ) );

      ## A cluster/transport problem the submitter can't fix, as opposed to a
      ## rejection/busy verdict that's either the job's own fault or routine
      ## contention. Lets markAutoflowSubmitFailed() decide whether the
      ## admin is owed a mail, without re-deriving it from message text.
      $infra_failure = $breaker_open || $never_started || $connect_failure;

      return array(
         'submit_ok' => false, 'job_id' => '', 'error' => $error, 'attempt' => $attempt,
         'infra_failure' => $infra_failure,
         ## Accumulated across every attempt above, not read off $result
         ## alone -- see the loop's own comment.
         'breaker_just_tripped' => $breakerJustTripped,
         'outcome' => dispatch_outcome_from_sbatch_result( $result ),
      );
   }

   ## Whether $sql, with each ? bound to the matching string in $args, returns a row.
   private function row_exists( $link, $sql, array $args )
   {
      $stmt = mysqli_prepare( $link, $sql );
      return $stmt
          && mysqli_stmt_bind_param( $stmt, str_repeat( 's', count( $args ) ), ...$args )
          && mysqli_stmt_execute( $stmt )
          && mysqli_stmt_store_result( $stmt )
          && mysqli_stmt_num_rows( $stmt ) > 0;
   }

   ## The operation for an unattended write about this job: no person, this file as the client,
   ## and an operation ID derived from the job, so a retry resolves to the first attempt.
   private function unattended_operation( $kind, array $parts )
   {
      global $dbname;
      $version = trim( (string) @file_get_contents( dirname( __DIR__ ) . '/VERSION' ) );
      $parts   = array_merge( array( (string) $dbname ), array_map( 'strval', $parts ) );
      return array( 'operationID'    => us3_unit_of_work::derived_operation_id( $kind, $parts ),
                    'kind'           => $kind,
                    'request'        => json_encode( $parts ),
                    'actingPersonID' => 0,
                    'client'         => trim( "lims/submit_slurm $version" ) );
   }

   ## Takes the run lock (its autoflowStages row), then the run's analysis rows, and returns the
   ## stage's row, or null when it does not exist.
   private function lock_autoflow_stage( us3_unit_of_work $uow, $requestID )
   {
      $run = $uow->rows( "SELECT autoflowID FROM autoflowAnalysis WHERE requestID = ?", 'i', array( $requestID ) );
      if ( ! $run )
         return null;
      $runID = (int) $run[ 0 ][ 'autoflowID' ];
      $uow->lock_root( 'gmpRun', $runID );
      $uow->lock_root( 'gmpAnalysis', $runID );
      $row = $uow->rows( "SELECT requestID, status FROM autoflowAnalysis WHERE requestID = ? FOR UPDATE", 'i', array( $requestID ) );
      return $row ? $row[ 0 ] : null;
   }

   ## A stage status no later step may overwrite, as the dispatch mirror also treats them.
   private function stage_has_ended( $status )
   {
      return in_array( strtolower( (string) $status ), array( 'failed', 'error', 'canceled', 'complete', 'done', 'finished' ), true );
   }

   ## Sets one autoflow stage's status as a unit of work, unless its status has ended.
   ## [ true or why not, whether $link may still be used ]. Each call is its own event, so its
   ## operation ID is unique; retries within the call reuse it.
   private function update_autoflow_stage( $link, $kind, $requestID, $hpcRequestID, $status, $message, array $parts )
   {
      $event  = array_merge( array( $requestID, (string) $hpcRequestID, uniqid( '', true ) ), $parts );
      $result = us3_unit_of_work::run( $link, $this->unattended_operation( $kind, $event ),
         function ( us3_unit_of_work $uow ) use ( $requestID, $status, $message ) {
            $row = $this->lock_autoflow_stage( $uow, (int) $requestID );
            if ( $row === null )
               return array( 'receipt' => array( 'autoflowAnalysis' => 'missing' ) );
            if ( $this->stage_has_ended( $row[ 'status' ] ) )
               return array( 'receipt' => array( 'autoflowAnalysis' => 'kept ' . $row[ 'status' ] ) );
            $uow->exec( "UPDATE autoflowAnalysis SET status = ?, statusMsg = ? WHERE requestID = ?", 'ssi',
                        array( $status, $message, (int) $requestID ) );
            return array( 'receipt' => array( 'autoflowAnalysis' => $status ) );
         } );
      if ( ! in_array( $result[ 'status' ], array( 'ok', 'replayed' ), true ) )
         return array( "autoflowAnalysis $requestID not updated ({$result['status']}: "
                     . ( isset( $result[ 'error' ] ) ? $result[ 'error' ] : '' ) . ")", $result[ 'session_cleared' ] );
      return array( true, $result[ 'session_cleared' ] );
   }

   private function exec_bound( $link, $sql, array $args )
   {
      $stmt = mysqli_prepare( $link, $sql );
      return $stmt
          && mysqli_stmt_bind_param( $stmt, str_repeat( 's', count( $args ) ), ...$args )
          && mysqli_stmt_execute( $stmt );
   }

   protected function pause( $seconds )
   {
      sleep( $seconds );
   }

   ## Run sbatch --parsable once via SSH and validate the result.
   ## Stdout and stderr are kept separate so --parsable's stdout is never
   ## contaminated by SSH warnings or sbatch error text.
   ## Returns ['ok' => bool, 'job_id' => string, 'error' => string].
   private function sbatchOnce( $cluster, $workdir, $attempt, $lastAttempt = false )
   {
      ## A dispatched attempt carries its token for lost-reply reconciliation.
      ## --comment, not the job name, which every user of a shared center sees.
      $comment    = $this->dispatchToken !== ''
                  ? ' --comment=' . self::dispatch_comment( $this->dispatchToken ) : '';
      $sbatch_cmd = "sbatch --parsable --get-user-env$comment $workdir/us3.slurm";
      $rx         = $this->remote( $cluster );

      ## retries => 0 deliberately. Neither remote_exec nor submit_slurm may
      ## repeat this non-idempotent operation without first reconciling it.
      ##
      ## No 'multiplex' here, unlike staging and the scontrol confirm: an
      ## OpenSSH mux master that dies after sending the exec request but
      ## before replying to this client re-runs the command over a fresh
      ## connection (mux.c's own fallback, not remote_exec's) -- for a read
      ## like a confirm that is harmless, but for sbatch it means two jobs
      ## from one call. A plain connection per attempt costs one extra
      ## connection per job and removes the window entirely.
      ##
      ## Timeout above remote_exec's own default: sbatch answers
      ## EAGAIN by retrying internally for up to ~120s/15 attempts before
      ## printing its own busy verdict (measured at ~121.4s). The default
      ## 120s command timeout used to kill it a fraction of a second before
      ## that verdict printed, so the caller saw "cluster unreachable
      ## (TIMED_OUT) ... outcome unknown" for a call that was about to give
      ## a clean, definite answer. 150s leaves room for sbatch's own budget
      ## to finish and still bounds the call.
      ## Validated the same way remote_exec validates its own timeouts:
      ## left unvalidated, 0 would remove the bound entirely, '2m' would
      ## become 2 seconds via the (int) cast, and 99999 would be accepted outright.
      $configured = $this->grid[ $cluster ][ 'sbatch_timeout_seconds' ]
                  ?? $GLOBALS[ 'global_sbatch_timeout_seconds' ] ?? null;

      if ( $configured !== null && ( ! is_int( $configured ) || $configured < 1 || $configured > 3600 ) )
      {
         throw new InvalidArgumentException(
            "submit_slurm: cluster '$cluster' sbatch_timeout_seconds must be an integer from 1 through 3600" );
      }

      $timeout = $configured ?? 150;

      ## Never silently shorten a cluster's own remote_exec_overrides
      ## command_timeout_seconds exception: that is a
      ## demonstrated timeout need for this specific login node, and
      ## sbatch_timeout_seconds's job is only to guarantee a FLOOR high
      ## enough for sbatch's own ~120s internal retry budget above, not to
      ## cap a cluster that already needs more than that for every call.
      $clusterOverride = $this->grid[ $cluster ][ 'remote_exec_overrides' ][ 'command_timeout_seconds' ] ?? null;

      if ( is_int( $clusterOverride ) && $clusterOverride > $timeout )
      {
         $timeout = $clusterOverride;
      }

      $res = $rx->run( $sbatch_cmd, [
         'retries'      => 0,
         'timeout'      => $timeout,
         'label'        => "sbatch attempt $attempt",
         ## See attemptSubmit()'s own comment: the last attempt gets a real
         ## try even with the breaker open, rather than a guaranteed refusal.
         'breaker_gate' => ! $lastAttempt,
      ] );

      $stdout_lines = $res[ 'stdout' ];
      $stdout_text  = $res[ 'text' ];
      $stderr_text  = $res[ 'stderr' ];
      $exit_code    = $res[ 'exit_code' ];

      ## Always log full diagnostics
      $this->message[] = "sbatchOnce (attempt $attempt): cmd={$res['cmd']}";
      $this->message[] = "sbatchOnce (attempt $attempt): exit=$exit_code class={$res['class']}";
      $this->message[] = "sbatchOnce (attempt $attempt): stdout=$stdout_text";
      if ( $stderr_text !== '' )
      {
         $this->message[] = "sbatchOnce (attempt $attempt): stderr=$stderr_text";
      }

      ## Single-line: $stdout_text/$stderr_text can each hold several lines
      ## of real output, which otherwise breaks this one log entry across
      ## several lines in the log file.
      elog2( "sbatchOnce (attempt $attempt): exit=$exit_code class={$res['class']}"
           . " stdout=" . str_replace( "\n", ' / ', $stdout_text )
           . " stderr=" . str_replace( "\n", ' / ', $stderr_text ) );

      ## Require a successful command before trusting its job ID.
      if ( ! $res[ 'ok' ] ) {
         $detail = $stderr_text !== '' ? $stderr_text : $stdout_text;
         $error  = remote_exec_infra_fault( $res )
                 ? "cluster unreachable ({$res['class']}): $detail"
                 : "sbatch exited $exit_code: $detail";

         return array( 'ok' => false, 'job_id' => '', 'error' => $error, 'class' => $res[ 'class' ],
                       'began'              => ! empty( $res[ 'began' ] ),
                       'breaker_open'       => ! empty( $res[ 'breaker_open' ] ),
                       'connect_failure'    => $rx->is_scheduler_rejection( $stderr_text ),
                       'definite_rejection' => $rx->is_scheduler_definite_rejection( $stderr_text ),
                       'busy'               => $rx->is_scheduler_busy( $stderr_text ),
                       ## attemptSubmit() reads this across every attempt, not
                       ## just the last one's result -- the breaker's own trip
                       ## happens on whichever attempt crosses its threshold,
                       ## never necessarily the last one sbatchOnce() tries
                       ## (the last attempt always runs for real regardless of
                       ## gate state, see attemptSubmit()'s own comment).
                       ## Without this key at all, that attempt's trip was
                       ## silently dropped on the floor and the admin was
                       ## never mailed.
                       'breaker_just_tripped' => ! empty( $res[ 'breaker_just_tripped' ] ) );
      }

      ## Parse --parsable output: "12345" or "12345;clustername"
      $job_id = $this->parseParsableSbatchOutput( $stdout_lines );

      if ( $job_id === '' ) {
         ## parse method already appended a specific error to $this->message
         return array( 'ok' => false, 'job_id' => '', 'error' => "invalid sbatch output: $stdout_text" );
      }

      return array( 'ok' => true, 'job_id' => $job_id, 'error' => '' );
   }

   ## Mark autoflow submission failed when no valid job ID was received, and
   ## notify. Every submission failure reaches this one function (staging,
   ## invalid config, or sbatch itself -- the three callers below, each
   ## naming its own $stage), so the notification lives here rather than in
   ## each caller.
   ##
   ## $infraFailure/$breakerJustTripped are meaningful only for the sbatch
   ## failure path (attemptSubmit()'s classification); the other two callers
   ## pass neither, which defaults both to false.
   ##
   ## Mail policy:
   ## - The site admin gets the full status message, From/Reply-To the site admin: once per trip
   ##   for an outage (the breaker opening), when no investigator can be told, and for every other
   ##   failure outside gridctl (a pool request, a web page), once per process for the same
   ##   failure so a web batch sends one. gridctl sends its own notice for what it drives.
   ## - The autoflow investigator and the interactive pool submitter (whose page stopped at
   ##   "Analysis Received") get a plain notice naming the request, never the status message's
   ##   internal detail, and are told the administrator knows only when that mail went out.
   ## - A direct web submission's user sees the failure on the page and gets no mail.
   protected function markAutoflowSubmitFailed( $statusMsg, $stage, $infraFailure = false, $breakerJustTripped = false )
   {
      if ( $this->deferFailure )
      {
         $this->deferredFailure = func_get_args();
         return;
      }
      global $dbusername, $dbpasswd, $dbhost, $dbname;
      global $ID, $is_cli;
      global $org_name, $global_site_admin_email;

      $autoflowID = ( $is_cli && $ID ) ? (int) $ID : 0;

      ## Admin notices go to the host's site admin (global_config.php), as the dispatch notices do: else
      ## listen-config's $admin_email where a gridctl process loaded it, else root@localhost. In an
      ## instance page $admin_email is that instance's contact, not the site admin.
      $siteAdmin = ! empty( $global_site_admin_email ) ? $global_site_admin_email
                 : ( ! empty( $GLOBALS[ 'listen_admin_email' ] ) ? $GLOBALS[ 'listen_admin_email' ] : 'root@localhost' );
      ## gridctl sends the one admin notice for a submission it drives, so common mailing too sent
      ## the same failure twice.
      $gridctlNotifiesAdmin = defined( 'US3_GRIDCTL_SUBMISSION' );

      $investigator_email = null;
      $tripleName         = null;
      $dbUnreachable      = false;

      ## The autoflow row and the investigator are looked up for an autoflow stage only.
      if ( $autoflowID > 0 )
      {
      ## Pooled, not a direct mysqli_connect()/mysqli_close() pair: a
      ## connect failure here returns null rather than throwing, so
      ## $dbUnreachable below reflects it without a try/catch.
      $link = db_connection_pool::shared()->checkout( $dbhost, $dbusername, $dbpasswd, $dbname );

      $dbUnreachable = ! $link;

      if ( $link )
      {
         try
         {
            ## Under the run lock, and only from a status that has not ended: a cancel the
            ## desktop made meanwhile is kept.
            $hpcRequestID = isset( $this->data[ 'job' ][ 'requestID' ] ) ? $this->data[ 'job' ][ 'requestID' ] : null;
            list( $done, $linkUsable ) = $this->update_autoflow_stage( $link, 'hpc.submit.failed', $autoflowID, $hpcRequestID,
                                                                       'SUBMIT_TIMEOUT', 'Job submission failed: ' . $statusMsg,
                                                                       array( 'failed', (string) $statusMsg ) );
            if ( $done !== true )
            {
               $this->message[] = "markAutoflowSubmitFailed: $done";
            }
            ## A connection whose session could not be cleared is not used again
            if ( ! $linkUsable )
            {
               db_connection_pool::shared()->release( $link, false );
               $link = null;
               $dbUnreachable = true;
            }

            ## The investigator's address and the run's own tripleName are
            ## looked up fresh here, not threaded in from a caller, since every
            ## one of the five analysis-type pages that reach submit_job()
            ## (2DSA_2.php, 2DSA-CG_2.php, DMGA_2.php, GA_3.php, PCSA_2.php)
            ## would otherwise need its own copy of this lookup. Done inside
            ## this try, before the pooled connection is released below -- not
            ## closed outright, since release() returns it to the pool for
            ## reuse by the next caller.
            $lookup_stmt = $link ? mysqli_prepare( $link,
               "SELECT p.email, a.tripleName FROM autoflowAnalysis a JOIN people p ON p.personID = a.invID"
             . " WHERE a.requestID = ?" ) : false;
            if ( $lookup_stmt )
            {
               mysqli_stmt_bind_param( $lookup_stmt, 'i', $autoflowID );
               mysqli_stmt_execute( $lookup_stmt );
               mysqli_stmt_bind_result( $lookup_stmt, $investigator_email, $tripleName );
               mysqli_stmt_fetch( $lookup_stmt );
               mysqli_stmt_close( $lookup_stmt );
            }
         }
         finally
         {
            db_connection_pool::shared()->release( $link );
         }
      }
      else
      {
         $this->message[] = "markAutoflowSubmitFailed: cannot connect to $dbhost:$dbname";
      }
      } ## end autoflow-only ($autoflowID > 0)

      $from_name = ! empty( $org_name ) ? $org_name : 'LIMS';
      $mail_headers = function ( $from ) use ( $from_name ) {
         return "From: $from_name Admin<$from>\n" . "Reply-To: $from_name<$from>\n"
              . "X-Mailer: PHP v" . phpversion() . "\n" . "MIME-Version: 1.0\n" . "Content-Transfer-Encoding: 8bit\n";
      };
      ## Every failure notice comes from the site admin, as the dispatch worker's do.
      $headers      = $mail_headers( $siteAdmin );
      $adminHeaders = $headers;

      ## The mail names the autoflow stage's request and triple, the HPC request the user knows,
      ## the analysis method and the submission step.
      $hpcRequest = (int) ( $this->data[ 'job' ][ 'requestID' ] ?? 0 );
      $method     = $this->data[ 'method' ] ?? '';

      $runDescription = ( $autoflowID > 0
                         ? "requestID=$autoflowID" . ( ! empty( $tripleName ) ? ", $tripleName" : '' )
                         : 'web submission' )
                       . ( $hpcRequest > 0 ? ", HPC request $hpcRequest" : '' )
                       . ( $method !== '' ? ", $method" : '' )
                       . " ($stage)";

      ## The admin notice goes first, so the user is told the administrator knows only when it went
      ## out: gridctl's own notice, the breaker trip, or common's own below.
      ## Under gridctl the notice is gridctl's: sent now, so the investigator mail below is told its outcome.
      $adminNotified = $gridctlNotifiesAdmin && function_exists( 'mail_submission_fail_to_admin' )
                     && mail_submission_fail_to_admin( $statusMsg ) === true;
      if ( $infraFailure && $breakerJustTripped && $gridctlNotifiesAdmin )
      {
         $this->breakerNotice = "the cluster's circuit breaker just opened; submissions that reach it"
                              . " over ssh are refused until its cooldown expires";
         $this->message[] = "ERROR: {$this->breakerNotice}";
      }
      elseif ( $infraFailure && $breakerJustTripped )
      {
         $adminNotified = $this->send_mail( $siteAdmin, "US3 cluster unreachable notification",
            "A LIMS job submission ($runDescription) failed because its cluster's circuit"
          . " breaker just opened:\n\n$statusMsg\n\nSubmissions that reach this cluster over ssh are"
          . " refused until the breaker's cooldown expires (work on the LIMS host's own cluster"
          . " goes on locally); this is sent once per trip, not once per refused submission.", $adminHeaders );
      }
      elseif ( ! $gridctlNotifiesAdmin && $autoflowID > 0 && ( empty( $investigator_email ) || $dbUnreachable ) )
      {
         ## No investigator can be told, so without this nobody would hear of the failure.
         $adminNotified = $this->send_mail( $siteAdmin, "US3 job submission failed ($runDescription)",
            "A LIMS job submission ($runDescription) failed and no investigator could be"
          . " notified ("
          . ( $dbUnreachable
            ? "the instance database could not be reached to look one up"
            : "no investigator e-mail on file" )
          . "):\n\n$statusMsg", $adminHeaders );
      }
      elseif ( ! $gridctlNotifiesAdmin && ! $infraFailure )
      {
         ## Outside gridctl (a pool request run by the dispatch worker, a web page) this is the one admin notice.
         ## A web batch fails each dataset alike: one notice per failure and process.
         static $told = array();
         $once = "$stage|$statusMsg";
         ## Only a sent notice is remembered, so a failed one is tried again for the next dataset.
         $adminNotified = ! empty( $told[ $once ] )
                       || ( $told[ $once ] = $this->send_mail( $siteAdmin, "US3 job submission failed ($runDescription)",
                              "A LIMS job submission ($runDescription) failed:\n\n$statusMsg", $adminHeaders ) );
      }

      if ( $autoflowID > 0 )
      {
         if ( ! empty( $investigator_email ) )
         {
            $this->send_mail( $investigator_email, "US3 job submission failed",
               "Your job submission ($runDescription) could not be completed."
             . ( $adminNotified ? " The system administrator has been notified and will follow up if further"
                                . " action is needed." : '' ), $headers );
         }
         else
         {
            $this->message[] = "markAutoflowSubmitFailed: no investigator email on file for requestID=$ID";
         }
      }
      elseif ( ( $stage === 'dispatch' || $this->reportingDispatchFailure ) && ! empty( $this->data[ 'db' ][ 'submitter' ] ) )
      {
         ## An interactive pool request left the submitter's page at "Analysis Received".
         $this->send_mail( $this->data[ 'db' ][ 'submitter' ], "US3 job submission failed",
            "Your job submission ($runDescription) could not be completed."
          . ( $adminNotified ? " The system administrator has been notified." : '' ), $headers );
      }
   }

   ## mail(), for the failure notices; true when the mail was accepted for delivery.
   protected function send_mail( $to, $subject, $body, $headers )
   {
      return (bool) mail( $to, $subject, $body, $headers );
   }

   ## Record the job in both databases and launch jobmonitor.
   ## After sbatch accepted the job, problems are WARNING: (the job is running);
   ## ERROR: is kept for submissions that did not happen.
   ## gfac.analysis must name each job's request: a job number alone is shared across clusters.
   ## Checked before anything is staged; a connection failure is left to the later steps.
   private function require_request_column()
   {
      global $globaldbuser, $globaldbpasswd, $globaldbhost, $globaldbname;

      $pool = db_connection_pool::shared();
      $gfac = $pool->checkout( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );
      if ( ! $gfac )
         return;
      try
      {
         $res = mysqli_query( $gfac, "SHOW COLUMNS FROM analysis LIKE 'HPCAnalysisRequestID'" );
      }
      finally
      {
         $pool->release( $gfac );
      }
      if ( $res && mysqli_num_rows( $res ) === 0 )
         throw new UnexpectedValueException( "the job-tracking database's analysis table has no HPCAnalysisRequestID column, which this release needs"
            . " to track a job; as root run php ~us3/lims/database/utils/uslims_upgrade.php --apply" );
   }

   public function update_db()
   {
      $ok = true;

      global $globaldbuser, $globaldbpasswd, $globaldbhost, $globaldbname;
      global $dbusername, $dbpasswd, $dbhost, $dbname;
      global $ID, $is_cli;

      $cluster   = $this->data[ 'job' ][ 'cluster_shortname' ];
      $requestID = $this->data[ 'job' ][ 'requestID' ];
      $slurm_id  = $this->data[ 'eprfile' ];
      $autoflowID = ( $is_cli && $ID ) ? $ID : 0;

      $pool = db_connection_pool::shared();

      ## Write to instance DB
      $link = $pool->checkout( $dbhost, $dbusername, $dbpasswd, $dbname );
      if ( ! $link ) {
         $this->message[] = "WARNING: job {$this->data['eprfile']}: cannot connect to $dbhost:$dbname - job is running but unrecorded";
         return false;
      }

      try
      {
         ## One unit of work: the result row and the run's analysis row together, in the lock
         ## order, as an unattended job. Replay-safe: a repeated call for the same accepted job
         ## returns the first call's receipt and keeps its row.
         $jobfile = $this->data[ 'jobfile' ];
         $result  = us3_unit_of_work::run( $link, $this->unattended_operation( 'hpc.submit.accepted',
                                           array( $requestID, $slurm_id, (int) $autoflowID ) ),
            function ( us3_unit_of_work $uow ) use ( $requestID, $slurm_id, $jobfile, $autoflowID ) {
               $uow->lock_root( 'HPCAnalysisRequest', (int) $requestID );
               $analysis = $autoflowID > 0 ? $this->lock_autoflow_stage( $uow, (int) $autoflowID ) : null;
               if ( ! $uow->rows( "SELECT 1 FROM HPCAnalysisResult WHERE HPCAnalysisRequestID = ? AND gfacID = ? LIMIT 1",
                                  'is', array( (int) $requestID, (string) $slurm_id ) ) )
                  $uow->exec( "INSERT INTO HPCAnalysisResult SET HPCAnalysisRequestID = ?, jobfile = ?, gfacID = ?",
                              'iss', array( (int) $requestID, (string) $jobfile, (string) $slurm_id ) );
               $stage = 'none';
               if ( $analysis !== null )
               {
                  $stage = $this->stage_has_ended( $analysis[ 'status' ] ) ? 'kept ' . $analysis[ 'status' ] : 'SUBMITTED';
                  if ( $stage === 'SUBMITTED' )
                     $uow->exec( "UPDATE autoflowAnalysis SET currentGfacID = ?, currentHPCARID = ?, status = 'SUBMITTED',"
                               . " statusMsg = 'Job submitted' WHERE requestID = ?", 'sii',
                                 array( (string) $slurm_id, (int) $requestID, (int) $autoflowID ) );
               }
               return array( 'receipt' => array( 'requestID' => (int) $requestID, 'gfacID' => (string) $slurm_id,
                                                  'autoflowAnalysis' => $stage ) );
            } );
         if ( ! $result[ 'session_cleared' ] ) {
            $pool->release( $link, false );
            $link = null;
         }
         if ( ! in_array( $result[ 'status' ], array( 'ok', 'replayed' ), true ) ) {
            $this->message[] = "WARNING: job {$this->data['eprfile']}: recording it failed ({$result['status']}: "
                             . ( isset( $result[ 'error' ] ) ? $result[ 'error' ] : '' ) . ") - job is running but unrecorded";
            return false;
         }
         $stage = isset( $result[ 'receipt' ][ 'autoflowAnalysis' ] ) ? $result[ 'receipt' ][ 'autoflowAnalysis' ] : 'none';
         if ( strpos( $stage, 'kept ' ) === 0 ) {
            $this->message[] = "NOTE: job {$this->data['eprfile']}: autoflowAnalysis $autoflowID was already "
                             . substr( $stage, 5 ) . " and is left as it is";
         }
      }
      finally
      {
         if ( $link )
            $pool->release( $link );
      }

      ## Write to global gfac DB (job tracking)
      $gfac_link = $pool->checkout( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );
      if ( ! $gfac_link ) {
         $this->message[] = "WARNING: job {$this->data['eprfile']}: cannot connect to global DB $globaldbhost:$globaldbname - "
                          . "job will not be tracked";
         return false;
      }

      try
      {
         ## Only set when this job went through a metascheduler pseudo-cluster
         ## (the dispatch worker records the member it chose); a direct submission to a
         ## named cluster leaves this column NULL, as it always has.
         $metaCluster = isset( $this->data[ 'job' ][ 'metaschedulerClusterExecuting' ] )
                      ? $this->data[ 'job' ][ 'metaschedulerClusterExecuting' ] : null;

         $columns = array( 'gfacID' => $slurm_id, 'autoflowAnalysisID' => $autoflowID, 'cluster' => $cluster,
                           'HPCAnalysisRequestID' => (int) $requestID )
                  + ( $metaCluster !== null ? array( 'metaschedulerClusterExecuting' => $metaCluster ) : array() )
                  + array( 'us3_db' => $dbname );
         ## Replay-safe: the same job of the same request at the same execution cluster is one row,
         ## since a reset controller reuses job numbers.
         $result = $this->row_exists( $gfac_link, "SELECT 1 FROM analysis WHERE gfacID=? AND us3_db=? "
                                    . "AND COALESCE(NULLIF(metaschedulerClusterExecuting,''),cluster)=? "
                                    . "AND HPCAnalysisRequestID=? LIMIT 1",
                                    array( $slurm_id, $dbname, $metaCluster !== null ? $metaCluster : $cluster,
                                           (int) $requestID ) )
                || $this->exec_bound( $gfac_link, "INSERT INTO analysis SET " . implode( ', ', array_map(
                       function ( $c ) { return "$c=?"; }, array_keys( $columns ) ) ), array_values( $columns ) );
         if ( ! $result && mysqli_errno( $gfac_link ) === 1054 ) {
            ## The column went after the request was staged: the ALTER needs no idle host, and the next repair tracks the job.
            $this->message[] = "WARNING: job {$this->data['eprfile']}: the job-tracking database's analysis table has no HPCAnalysisRequestID column, so the job is"
                             . " not tracked. As root run mysql -u root -p -e 'ALTER TABLE `$globaldbname`.analysis ADD COLUMN"
                             . " HPCAnalysisRequestID int(11) DEFAULT NULL AFTER us3_db'; tracking resumes at the next repair";
            $ok = false;
         } elseif ( ! $result ) {
            $this->message[] = "WARNING: job {$this->data['eprfile']}: job-tracking record insert failed - job will not be tracked or "
                             . "cleaned up: " . mysqli_error( $gfac_link );
            $ok = false;
         }
      }
      finally
      {
         $pool->release( $gfac_link );
      }

      $this->message[] = "DB updated: requestID=$requestID slurm_id=$slurm_id";

      ## Run the monitor as us3; use sudo only when PHP runs under another account.
      $monitor_host = getenv( 'US3_JOBMONITOR_SSH_HOST' );

      if ( $monitor_host !== false && $monitor_host !== '' ) {
         ## The deployment's own LIMS host, never the job's compute cluster.
         $res = $this->launch_monitor_over_ssh( $monitor_host, $dbname, $slurm_id, $requestID,
                                                $this->execution_cluster() );
         $exit_code = $res[ 'class' ] === remote_exec::OK ? 0 : 1;
         if ( $exit_code !== 0 )
         {
            $this->message[] = "WARNING: job {$this->data['eprfile']}: monitor transport failed: " . $res[ 'class' ];
         }
      } else {
         $php     = escapeshellarg( $this->monitor_php_binary() );
         $monitor = escapeshellarg( $this->monitor_script() );
         ## The execution cluster fixes which gfac.analysis row is this job's when
         ## two clusters reuse a job number.
         $args    = escapeshellarg( (string) $dbname ) . ' ' . escapeshellarg( (string) $slurm_id )
                  . ' ' . escapeshellarg( (string) $requestID )
                  . ' ' . escapeshellarg( (string) $this->execution_cluster() );

         $whoami  = function_exists( 'posix_geteuid' ) && function_exists( 'posix_getpwuid' )
                    ? ( posix_getpwuid( posix_geteuid() )[ 'name' ] ?? '' )
                    : '';

         if ( $whoami === 'us3' || $whoami === '' )
         {
            $cmd = "nice -15 $php $monitor $args 2>&1";
         }
         else
         {
            ## NOPASSWD rules match sudo's direct command; keep PHP there and wrap sudo with nice.
            ## Both are admin-set via $global_jobmonitor_php/_script, same as $monitor above: quoted
            ## for hygiene, not because a hole was found, but a value typed into global_config.php is
            ## still a value this command line has to carry safely.
            $cmd = "nice -15 sudo -u us3 " . escapeshellarg( $this->monitor_sudo_php() ) . " $monitor $args 2>&1";
         }

         exec( $cmd, $null, $exit_code );
      }

      if ( $exit_code !== 0 ) {
         ## A failed monitor launch leaves the recorded job without monitoring.
         $this->message[] = "WARNING: job {$this->data['eprfile']}: jobmonitor launch failed (exit=$exit_code) - job will not "
                          . "be monitored";
         $ok = false;
      } else {
         $this->message[] = "jobmonitor launch: exit=$exit_code";
      }

      return $ok;
   }

   public function close_transport() { /* no-op: no persistent transport */ }

   ## PHP_BINARY may name php-fpm; use the CLI binary for the monitor.
   protected function monitor_php_binary( $sapi = PHP_SAPI, $binary = PHP_BINARY,
                                          $bindir = PHP_BINDIR )
   {
      return $sapi === 'cli' && $binary !== '' ? $binary : $bindir . '/php';
   }

   /**
    * Which cluster identity the model's frozen mapping should be asked
    * about, kept separate from where the job actually went.
    *
    * WHY SEPARATE. The destination is whatever this install calls the
    * cluster it submits to -- 'us3iab-node0' for a co-located appliance
    * cluster, say. The model was fitted against the historical identities
    * runtime_cluster_map.php knows (real site hostnames), which a local or
    * renamed entry will almost never match. Without a way to tell the
    * advisory "score this as if it went to X", every submission from an
    * install whose cluster names don't happen to match one of those reads
    * 'unsupported' forever, regardless of whether the model could otherwise
    * have scored it.
    *
    * One shared resolution for every family: this runs once per submission,
    * before the family is even known, and feeds the same identity into
    * whichever family's model ends up being asked.
    *
    * @return array{identity: string, source: string} source is 'configured'
    *         when the entry sets prediction_cluster_name, 'fallback_name'
    *         when it falls back to the entry's own name (this call's
    *         previous and only behavior), or 'fallback_alias' when even
    *         that is missing and the cluster's short name is used as-is.
    */
   protected function resolvePredictionClusterIdentity( $cluster )
   {
      $details = isset( $this->grid[ $cluster ] ) ? $this->grid[ $cluster ] : array();

      ## is_string(): like 'edit_filename' (a dataset file list that can
      ## genuinely be an array), prediction_cluster_name -- an admin-set
      ## cluster_details value, not user input -- converts to "Array" if
      ## it is ever mistakenly configured as one. (string)
      ## alone does not protect against that: casting an array to string
      ## produces the literal string "Array" (PHP Notice/Warning), not a
      ## usable identity. Falls through to the next tier below instead,
      ## same as the key simply being unset or empty.
      if ( isset( $details[ 'prediction_cluster_name' ] )
         && is_string( $details[ 'prediction_cluster_name' ] )
         && $details[ 'prediction_cluster_name' ] !== '' )
      {
         return array( 'identity' => $details[ 'prediction_cluster_name' ], 'source' => 'configured' );
      }

      if ( isset( $details[ 'name' ] ) && $details[ 'name' ] !== '' )
      {
         return array( 'identity' => (string) $details[ 'name' ], 'source' => 'fallback_name' );
      }

      return array( 'identity' => (string) $cluster, 'source' => 'fallback_alias' );
   }

   ## Null when it cannot be computed, so a bad parameter costs this one column and not the record.
   protected function advisory_maxwall_seconds( $cluster, $plan )
   {
      try {
         return isset( $plan[ 'resolved_groups' ] )
              ? (int) round( $this->maxwall( $cluster, $plan[ 'resolved_groups' ] ) * 60 ) : null;
      } catch ( Throwable $e ) {
         return null;
      }
   }

   /**
    * Hand the advisory path what it needs and forget about it.
    *
    * Called from submit() and observe_accepted(), not write_slurm_script(): the
    * job id now exists, and this only fires once update_db() has returned
    * true, i.e. after sbatch has already run and the submission is otherwise
    * committed. Kept off the critical path that way on purpose -- see the
    * README for why.
    *
    * Swallows everything. An advisory failure is not a submission failure.
    * Returns the advisory's status, or null when it did not run.
    */
   protected function observe_runtime_advisory( $cluster, $requestID, $plan, $walltime, $wallmins, $job_id = '' )
   {
      ## Checked directly, not through the class, so the switch stays a single
      ## global lookup and nothing is required when it is off: that promise is
      ## stated in class/prediction/README.md and belongs to this call site,
      ## not to the class, which cannot load itself.
      if ( empty( $GLOBALS[ 'global_runtime_advisory_enabled' ] ) )
      {
         return null;
      }

      ## The same clock as runtime_advisory::clock(), started before the load and
      ## connection checkouts so evaluate_us is the hook's whole cost but the write.
      $started = function_exists( 'hrtime' ) ? hrtime( true ) : (int) round( microtime( true ) * 1e9 );

      try {
         ## include_once, not require_once: a missing file here is the same
         ## "advisory unusable" case this whole call swallows, not a reason
         ## to take the submission down with a compile error after the job
         ## is already recorded.
         if ( ! class_exists( 'runtime_advisory' ) )
         {
            global $class_dir;
            include_once $class_dir . 'prediction/runtime_advisory.php';
         }

         if ( ! class_exists( 'runtime_advisory' ) )
         {
            ## Otherwise this is silent apart from PHP's own include warning,
            ## which goes to the PHP error log, not where an admin looking
            ## into the advisory would think to check. Covers both this file
            ## being missing and one of its own siblings being missing or
            ## broken (runtime_advisory.php degrades the same way for that).
            ##
            ## Once per process, not once per job: a missing/broken install
            ## stays missing/broken for the life of the process, so logging
            ## this on every submission just repeats the same line once per
            ## job, forever, until someone fixes the install.
            static $warned = false;
            if ( ! $warned )
            {
               $warned = true;
               elog2( "runtime advisory: request $requestID: class not available"
                    . " after loading prediction/runtime_advisory.php; advisory skipped"
                    . " for the rest of this process" );
            }
            return null;
         }

         global $dbusername, $dbpasswd, $dbhost, $dbname;
         global $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname;

         $job     = isset( $this->data[ 'job' ] ) ? $this->data[ 'job' ] : array();
         $dataset = isset( $this->data[ 'dataset' ][ 0 ] ) ? $this->data[ 'dataset' ][ 0 ] : array();
         $files   = isset( $dataset[ 'files' ] ) ? $dataset[ 'files' ] : array();

         $link = db_connection_pool::shared()->checkout( $dbhost, $dbusername, $dbpasswd, $dbname );
         $gfac = db_connection_pool::shared()->checkout( $globaldbhost, $globaldbuser, $globaldbpasswd, $globaldbname );

         $predictionIdentity = $this->resolvePredictionClusterIdentity( $cluster );

         $status = runtime_advisory::observe( array(
            'us3_db'      => $dbname,
            'request_id'  => $requestID,
            'gfac_id'     => (string) $job_id,
            ## Checked against the artifact's family: another method's request
            ## can carry enough of the same parameter names to be scored.
            'method'      => isset( $this->data[ 'method' ] ) ? $this->data[ 'method' ] : '',
            ## The entry's name, which is what the request actually went to.
            'destination' => isset( $this->grid[ $cluster ][ 'name' ] )
                             ? $this->grid[ $cluster ][ 'name' ] : $cluster,
            ## The identity the model's frozen mapping is keyed on -- not
            ## always the same as the destination above (see
            ## resolvePredictionClusterIdentity()).
            'prediction_cluster'        => $predictionIdentity[ 'identity' ],
            'prediction_cluster_source' => $predictionIdentity[ 'source' ],

            'parameters'    => isset( $job[ 'jobParameters' ] ) ? $job[ 'jobParameters' ] : array(),
            'speedsteps'    => isset( $dataset[ 'speedsteps' ] ) ? $dataset[ 'speedsteps' ] : array(),
            'simpoints'     => isset( $dataset[ 'parameters' ][ 'simpoints' ] )
                               ? $dataset[ 'parameters' ][ 'simpoints' ] : null,
            ## is_string(): some dataset shapes carry 'edit' as an array (more
            ## than one file), and an array reaching here unchanged becomes
            ## the literal string "Array" downstream (a PHP Notice/Warning,
            ## "Array to string conversion") the first time it is used in a
            ## string context, instead of the filename this is actually for.
            'edit_filename' => isset( $files[ 'edit' ] ) && is_string( $files[ 'edit' ] )
                                ? $files[ 'edit' ] : null,

            ## The incumbent, and what is actually being emitted, recorded apart.
            'formula_reference_seconds' => (int) $wallmins * 60,
            ## Unscaled maxwall(), which the models' multipliers were fitted against. The
            ## live reference above can be scaled, or a cluster's whole limit.
            'maxwall_reference_seconds' => $this->advisory_maxwall_seconds( $cluster, $plan ),
            'emitted_directive'         => $walltime,
            'requested_ranks'           => isset( $plan[ 'total_tasks' ] ) ? $plan[ 'total_tasks' ] : null,

            'link'       => $link,
            'gfac_link'  => $gfac,
            'started_ns' => $started,
         ) );

         ## A failed write on any status, not only record_error, is explained by
         ## $gfac's error: a missing table or column is named in the log rather
         ## than leaving a status with no row behind it.
         $stored    = runtime_advisory::last_record_stored();
         $gfacError = ( $gfac && $stored === false ) ? mysqli_error( $gfac ) : '';

         ## Not closed here: both are pooled connections (see the finally
         ## block below), and this class never closes a pooled connection
         ## itself -- only release() may return it to, or discard it from,
         ## the pool. Closing it here and then still calling release() on
         ## it handed the pool a connection already dead, which is_alive()'s
         ## own query probe can misread as still alive on PHP 7.2 (a
         ## closed mysqli's query returns NULL there, not false), so the
         ## next checkout() got handed a dead connection and every query
         ## on it silently failed.
         ##
         ## The one place that notices a status other than 'ok' or a lost row, so
         ## artifact, input or table trouble is visible without querying
         ## gfac.runtime_prediction.
         if ( $status !== 'ok' || $stored === false )
         {
            elog2( "runtime advisory: request $requestID status $status"
                 . ( $stored === false ? '; record not written' : '' )
                 . ( $gfacError !== '' ? " ($gfacError)" : '' ) );
         }
         return $status;
      } catch ( Throwable $e ) {
         ## Deliberately silent beyond the log: the job is what matters here.
         elog2( 'runtime advisory: ' . $e->getMessage() );
         return null;
      } finally {
         ## Pooled connections, not closed: this method runs once per job on the
         ## same credentials submit()/update_db() already used, so releasing
         ## back to the pool here is what lets those earlier checkouts actually
         ## get reused instead of each opening its own connection.
         if ( isset( $link ) )
         {
            db_connection_pool::shared()->release( $link );
         }
         if ( isset( $gfac ) )
         {
            db_connection_pool::shared()->release( $gfac );
         }
      }
   }

   /**
    * The monitor script, for every way of launching it.
    *
    * One source, because the path was written out twice: once for the local
    * launch and once for the launch over ssh. Two literals for one fact drift,
    * and a monitor that does not start leaves a running job unwatched, which is
    * not visible until the job finishes and nothing collects it.
    *
    * Override with $global_jobmonitor_script. The default is where every
    * deployment puts it.
    */
   protected function monitor_script()
   {
      $configured = isset( $GLOBALS[ 'global_jobmonitor_script' ] )
                    ? trim( (string) $GLOBALS[ 'global_jobmonitor_script' ] ) : '';

      return $configured !== '' ? $configured : self::MONITOR_SCRIPT;
   }

   /**
    * The interpreter named in the sudo command, which is deliberately not
    * monitor_php_binary(): a NOPASSWD rule matches the command exactly, so this
    * has to be the path the rule was written for, not whichever interpreter is
    * serving this request. Change this and the sudoers rule together.
    *
    * Override with $global_jobmonitor_php.
    */
   protected function monitor_sudo_php()
   {
      $configured = isset( $GLOBALS[ 'global_jobmonitor_php' ] )
                    ? trim( (string) $GLOBALS[ 'global_jobmonitor_php' ] ) : '';

      return $configured !== '' ? $configured : self::MONITOR_SUDO_PHP;
   }

   ## Launch through the LIMS host when the web pool cannot spawn the monitor.
   ## The monitor must daemonize and close its streams before SSH returns.
   ## The host key must be installed during provisioning.
   protected function launch_monitor_over_ssh( $host, $dbname, $jobID, $requestID, $cluster = '' )
   {
      if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $host ) )
      {
         throw new InvalidArgumentException( 'Invalid US3_JOBMONITOR_SSH_HOST' );
      }
      $rx = new remote_exec( 'lims-jobmonitor', [
         'lims-jobmonitor' => [ 'name' => $host, 'login' => 'us3@' . $host, 'sshport' => 22,
                               'ssh_host_key_policy' => 'yes' ],
      ], 'elog2' );
      $rx->set_executor( function ( $cmd, &$output, &$exit_code ) {
         $this->runExec( $cmd, $output, $exit_code );
      } );
      ## The remote host runs this as us3, so the interpreter is that host's,
      ## not this request's: the same value the sudo rule names. Quoted like
      ## the arguments below: both come from $global_jobmonitor_php/_script,
      ## admin-set values this command line still has to carry safely.
      $cmd = escapeshellarg( $this->monitor_sudo_php() ) . ' ' . escapeshellarg( $this->monitor_script() ) . ' '
           . escapeshellarg( $dbname ) . ' ' . escapeshellarg( (string) $jobID )
           . ' ' . escapeshellarg( (string) $requestID )
           . ( (string) $cluster !== '' ? ' ' . escapeshellarg( (string) $cluster ) : '' );
      ## A lost response may follow a successful launch. Do not launch twice.
      return $rx->run( $cmd, [ 'retries' => 0 ] );
   }

   /**
    * A plan to stage carries the directory the job is staged in. The plan is stored with the
    * dispatch attempt (dispatch_attempt.planJson), so a fresh worker recovering an accepted
    * attempt names the directory its job runs in even when the layout, the work area or the
    * host's name has changed since (ultrascan-tickets#1422). A sizing-only plan carries none.
    */
   public function candidate_plan( $cluster, array $options = [] )
   {
      $plan      = parent::candidate_plan( $cluster, $options );
      $requestID = $this->data[ 'job' ][ 'requestID' ] ?? null;
      if ( ! empty( $plan[ 'ok' ] ) && empty( $options[ 'sizing_only' ] ) && $requestID !== null
           && isset( $this->grid[ $cluster ][ 'workdir' ] ) )
      {
         $plan[ 'job_directory' ] = $this->workdir( $cluster, $requestID );
         $plan[ 'hash' ]          = self::plan_hash( $plan );
      }
      return $plan;
   }

   ## -------------------------------------------------------------------------
   ## Private helpers
   ## -------------------------------------------------------------------------

   ## The directory a plan's job is staged in (candidate_plan()); '' for a plan made before plans
   ## carried one, by code that staged every job in <workdir>/<database>-<request>.
   private static function plan_job_directory( $plan )
   {
      $dir = is_array( $plan ) ? ( $plan[ 'job_directory' ] ?? '' ) : '';
      return is_string( $dir ) ? $dir : '';
   }

   ## The directory this job is staged and submitted in: the frozen plan's (stage_planned()), else the
   ## one this host's configuration gives now (submit(), which stages without a frozen plan).
   private function job_directory( $cluster, $requestID )
   {
      $dir = self::plan_job_directory( $this->frozenPlan );
      return $dir !== '' ? $dir : $this->workdir( $cluster, $requestID );
   }

   ## The directory a job was staged in by code whose plans carried none (plan_job_directory()): the
   ## last "cd" line of the us3.slurm that staging wrote in the request's directory, the rule gridctl's
   ## cleanup.php reads the job script by. The work area or the layout may have changed since, so it is
   ## never worked out again. Throws when that script is gone or names no directory for this request:
   ## track_accepted() then reports that the job's tracking still needs to be restored.
   private function staged_job_directory( $requestID )
   {
      $jobid  = $this->data[ 'db' ][ 'name' ] . sprintf( "-%06d", $requestID );
      $script = is_file( 'us3.slurm' ) ? (string) file_get_contents( 'us3.slurm' ) : '';
      $dir    = preg_match_all( '#^cd ([A-Za-z0-9._/-]+)$#m', $script, $m ) ? end( $m[ 1 ] ) : '';
      if ( basename( $dir ) !== $jobid )
      {
         throw new UnexpectedValueException( "the directory request $requestID was staged in is unknown: "
            . ( $script === '' ? 'its job script us3.slurm is not in ' . getcwd()
                               : 'the us3.slurm in ' . getcwd() . " changes into no directory named $jobid" ) );
      }
      return $dir;
   }

   ## Build the remote working directory path for this request. On a remote cluster it is
   ## <workdir>/ultrascan/<submitting host>/<database>-<request>: LIMS hosts that share a
   ## cluster account and its work area then never share a job directory, since two hosts
   ## can have instances of the same name (ultrascan-tickets#1422). A local entry
   ## ('localhost' => true) keeps <workdir>/<database>-<request>. gridctl's cleanup.php reads
   ## the directory back from the script's "cd" line (HPCAnalysisResult.jobfile).
   private function workdir( $cluster, $requestID )
   {
      $jobid = $this->data[ 'db' ][ 'name' ] . sprintf( "-%06d", $requestID );
      $base  = rtrim( $this->grid[ $cluster ][ 'workdir' ], '/' );
      if ( $this->is_local_entry( $cluster ) ) {
         return "$base/$jobid";
      }
      return "$base/ultrascan/" . $this->submit_host() . "/$jobid";
   }

   ## Whether $cluster's entry says 'localhost' => true, read as remote_exec reads it (a string
   ## 'false' is not local).
   private function is_local_entry( $cluster )
   {
      return remote_exec::localhost_flag( $this->grid[ $cluster ][ 'localhost' ] ?? false );
   }

   ## The LIMS host this job is submitted from: the host part of the instance's $org_site
   ## (config.php, "<host>/<instance>"). Every submission path has loaded that config: dbinst's
   ## pages (lib/submit_result.php, also when gridctl's submitone.php drives them) and gridctl's
   ## dispatchone.php. The job's gateway id is not used: submitone.php sets it to the cluster's
   ## name. '' when $org_site is unset, still the template's placeholder, or not a host name.
   private function submit_host()
   {
      $host = strtolower( explode( '/', (string) ( $GLOBALS[ 'org_site' ] ?? '' ), 2 )[ 0 ] );
      if ( $host === '' || strpos( $host, 'change-me' ) !== false ) {
         return '';
      }
      return preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $host ) ? $host : '';
   }

   ## Build the input tar filename for this request
   private function tarfile()
   {
      return sprintf( "hpcinput-%s-%s-%05d.tar",
         $this->data[ 'db' ][ 'host' ],
         $this->data[ 'db' ][ 'name' ],
         $this->data[ 'job' ][ 'requestID' ] );
   }


   ## One remote_exec instance per cluster, reused for every call this
   ## submit_slurm object makes to that cluster: remote() used
   ## to build a fresh instance every call -- 5 per submission (login(),
   ## sbatchOnce(), ssh(), scp(), confirmSlurmJob()) -- so remote_exec's own
   ## per-instance "mux unusable"/"control directory warned" memory never
   ## survived from one call to the next within the same submission, and
   ## every multiplexed call after a denied bind()/link() paid the same
   ## wasted connect again. isset(), not ??=, for PHP 7.2 compatibility.
   private $rx_cache = [];

   /** Build the cluster transport using this object's executor. */
   protected function remote( $cluster )
   {
      if ( ! isset( $this->rx_cache[ $cluster ] ) )
      {
         $rx = new remote_exec( $cluster, $this->grid, 'elog2' );
         $rx->set_executor( function ( $cmd, &$output, &$exit_code ) {
            $this->runExec( $cmd, $output, $exit_code );
         } );
         $this->rx_cache[ $cluster ] = $rx;
      }

      return $this->rx_cache[ $cluster ];
   }

   ## Run a command on the cluster. Returns remote_exec's classified result.
   ## multiplex: true unless the caller overrides it, since this and scp()
   ## below are the staging calls (mkdir, then the copy) a submission makes
   ## to the same login one after another -- the one case the shared ssh
   ## connection is actually meant for. sbatch itself does not go through
   ## this helper and deliberately does not multiplex (see sbatchOnce()).
   ## Other callers (gridctl's probes, results fetch, queue viewer) go
   ## through remote_exec directly and so never set it either.
   private function ssh( $cluster, $remote_cmd, $opts = [] )
   {
      $res = $this->remote( $cluster )->run( $remote_cmd,
         $opts + [ 'multiplex' => true, 'retries' => remote_exec::STAGING_RETRIES ] );
      $this->recordRemote( 'exec', $res );
      return $res;
   }

   ## Copy staged files to the cluster over SCP. A larger retry budget than
   ## the transport default: unlike a monitor poll, a dropped staging
   ## connection fails the whole submission outright, with nothing that
   ## retries it again on its own a few seconds later.
   private function scp( $cluster, $files, $dest, $opts = [] )
   {
      $res = $this->remote( $cluster )->copy_to( $files, $dest,
         $opts + [ 'multiplex' => true, 'retries' => remote_exec::STAGING_RETRIES ] );
      $this->recordRemote( 'copy', $res );
      return $res;
   }

   ## Append transport diagnostics to the submission messages.
   private function recordRemote( $label, $res )
   {
      $error = '';
      if ( ! $res[ 'ok' ] ) {
         $detail = $res[ 'stderr' ] !== '' ? $res[ 'stderr' ] : $res[ 'text' ];
         $error = "  err=$detail";
      }
      $this->message[] = "$label: {$res['cmd']}  exit={$res['exit_code']}"
                       . "  class={$res['class']}  attempts={$res['attempts']}" . $error;
   }

   ## Overridable executor for shell commands.
   protected function runExec( $cmd, &$output, &$exit_code )
   {
      $output = [];
      exec( $cmd, $output, $exit_code );
   }

   ## Parse sbatch --parsable stdout lines.
   ## Valid forms: "12345"  or  "12345;clustername"
   ## Returns the numeric job ID string on success, empty string on any failure.
   private function parseParsableSbatchOutput( $stdout_lines )
   {
      ## --parsable emits exactly one line; use the first non-empty line
      $line = '';
      foreach ( $stdout_lines as $l ) {
         $l = trim( $l );
         if ( $l !== '' ) { $line = $l; break; }
      }

      if ( $line === '' ) {
         $this->message[] = "ERROR: sbatch --parsable returned empty stdout";
         return '';
      }

      ## Strip optional cluster suffix: "12345;clustername" → "12345"
      $job_id_str = explode( ';', $line )[0];

      ## Validate: must be purely numeric and non-zero
      if ( ! preg_match( '/^\d+$/', $job_id_str ) || (int)$job_id_str === 0 ) {
         $this->message[] = "ERROR: sbatch --parsable output is not a valid job ID: '$line'";
         return '';
      }

      return $job_id_str;
   }

   ## Confirm the submitted job is visible to Slurm via scontrol show job.
   ## This is a best-effort check: a lookup failure is logged but does not
   ## abort submission — the ID came from a successful --parsable response.
   private function confirmSlurmJob( $cluster, $slurm_job_id )
   {
      ## Skip retries for this optional check to avoid delaying submission.
      $res = $this->remote( $cluster )->run( "scontrol show job $slurm_job_id", [
         'retries'   => 0,
         'label'     => 'scontrol confirm',
         'multiplex' => true,
      ] );

      if ( $res[ 'ok' ] ) {
         $this->message[] = "submit_job: scontrol confirmed job $slurm_job_id exists";
         elog2( "submit_job: scontrol confirmed job $slurm_job_id" );
         ## A submit plugin that rewrites the comment disables reconciliation at this cluster.
         if ( $this->dispatchToken !== '' )
         {
            $this->commentKept = strpos( $res[ 'text' ], 'Comment=' . self::dispatch_comment( $this->dispatchToken ) ) !== false;
            if ( ! $this->commentKept )
               elog2( "submit_job: cluster $cluster did not keep the dispatch comment on job $slurm_job_id" );
         }
         return;
      }

      $detail = $res[ 'stderr' ] !== '' ? $res[ 'stderr' ] : $res[ 'text' ];
      $this->message[] = "WARNING: scontrol show job $slurm_job_id failed"
                       . " (exit={$res['exit_code']} class={$res['class']}): $detail";
      elog2( "submit_job: scontrol check failed for job $slurm_job_id class={$res['class']}: $detail" );
      ## Not fatal: --parsable already gave us a valid ID, and a transport
      ## fault here says nothing about whether the job was accepted.
   }

   ## Walltime precedence: usemaxtime, wall_override, then maxwall() * 3.
   ## Clamp estimates and overrides to maxtime; zero means unlimited.
   ## The #SBATCH lines for a plan, in submission order. Real submission and
   ## sbatch --test-only assessment both render from this, so they agree.
   public static function plan_directives( array $plan, $requestID, $workdir )
   {
      $lines = [
         "#SBATCH -p {$plan['partition']}",
         "#SBATCH -J US3_Job_$requestID",
         "#SBATCH -N {$plan['node_count']}",
         "#SBATCH -n {$plan['total_tasks']}",
         "#SBATCH --ntasks-per-node={$plan['tasks_per_node']}",
         "#SBATCH -t {$plan['walltime']}",
         "#SBATCH -e $workdir/stderr",
         "#SBATCH -o $workdir/stdout",
      ];
      foreach ( $plan[ 'site_directives' ] as $directive )
      {
         $lines[] = $directive;
      }
      if ( $plan[ 'priority_directive' ] !== '' )
      {
         $lines[] = $plan[ 'priority_directive' ];
      }
      return $lines;
   }

   ## Return the environment setup block for the Slurm script.
   ## Reads env_script_lines directly from cluster config.
   ## Ensures the block is separated from the surrounding script with a trailing newline.
   private function buildEnvLines( $cfg )
   {
      ## The key must be present: an old config without it would start the job
      ## with no modules or MPI and fail at runtime. An empty value is a
      ## deliberate "nothing to set up" (binaries already on the default PATH).
      if ( ! array_key_exists( 'env_script_lines', $cfg ) )
      {
         throw new UnexpectedValueException( "cluster has no env_script_lines in global_config.php"
            . " (use '' if it needs none); add it to the cluster's entry in global_config.php" );
      }
      $block = trim( (string) $cfg[ 'env_script_lines' ] );
      return $block !== '' ? "\n" . $block . "\n\n" : "\n";
   }

}
