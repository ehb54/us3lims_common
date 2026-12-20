<?php
// Run with php tests/walltime_test.php. No database or Slurm installation needed.
if ( PHP_SAPI !== 'cli' ) {
   http_response_code( 404 );
   exit;
}
require_once __DIR__ . '/../class/jobsubmit.php';

$job = new class extends jobsubmit {
   public function __construct() {}
   public function maxwall( $cluster = null, $mgroupcount = null ) { return 55; }
};

$pinned = [ 'usemaxtime' => true, 'maxtime' => 0 ];
foreach ( [
   [ $pinned, '48:00:00', 2880 ],
   [ $pinned + [ 'allow_unlimited' => 'false' ], '48:00:00', 2880 ],
   [ $pinned + [ 'allow_unlimited' => true ], '00:00:00', 999999 ],
   [ [ 'usemaxtime' => true, 'maxtime' => 90, 'allow_unlimited' => true ], '01:30:00', 90 ],
   [ [ 'maxtime' => 0 ], '02:45:00', 165 ],
   [ [ 'wall_override' => 0.5 ], '00:01:00', 1 ],
] as list( $cfg, $time, $minutes ) ) {
   $actual = $job->resolve_walltime( $cfg, 'test', 1 );
   if ( $actual !== [ $time, $minutes, '' ] ) {
      fwrite( STDERR, 'Unexpected walltime for ' . json_encode( $cfg ) . ': ' . json_encode( $actual ) . PHP_EOL );
      exit( 1 );
   }
}
