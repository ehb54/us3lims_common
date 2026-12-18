<?php
// Submission progress as plain markup, so CSP allows it; common.css shows only the newest line.
function submit_progress( $msg )
{
  static $styled = false;

  if ( PHP_SAPI === 'cli' )
    return;

  if ( ! $styled )
  {
    // The progress response starts before the result header. Set standards mode now.
    echo "<!DOCTYPE html>\n";
    require_once dirname( __DIR__ ) . '/asset_url.php';
    foreach ( array( '/common/css/utilities.css', '/common/css/common.css' ) as $css )
    {
      echo "<link rel='stylesheet' type='text/css' href='" . us3lims_asset_url( $css, getcwd() ) . "' />\n";
    }
    define( 'USLIMS_PROGRESS_DOCUMENT_STARTED', true );
    $styled = true;
  }

  echo "<div class='submit-progress'>" . htmlspecialchars( $msg, ENT_COMPAT | ENT_HTML401 ) . "</div>\n";

  // A buffer not started with PHP_OUTPUT_HANDLER_FLUSHABLE (e.g. gridctl
  // submitone.php's) raises a notice on ob_flush(); ob_get_level() alone
  // doesn't tell flushable apart from that.
  $status = ob_get_status();
  if ( ! empty( $status ) && ( $status[ 'flags' ] & PHP_OUTPUT_HANDLER_FLUSHABLE ) )
    ob_flush();
  flush();
}
