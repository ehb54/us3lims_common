<?php
/*
 * asset_url_test.php
 *
 * Tests asset_url.php against temporary checkouts, then scans the checkouts
 * named on the command line for CSS or JS tags without the version key and
 * for hand-typed keys. Exits nonzero on any failure.
 *
 *   php tests/asset_url_test.php [checkout ...]
 *   php tests/asset_url_test.php /srv/www/htdocs/common /srv/www/htdocs/uslims3 /srv/www/htdocs/uslims3/uslims3_newlims /srv/www/htdocs/uslims3/uslims3_X
 */

if ( PHP_SAPI !== 'cli' )
{
  http_response_code( 404 );
  exit();
}

const PAGE_A   = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const PAGE_B   = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const COMMON_A = 'cccccccccccccccccccccccccccccccccccccccc';
const COMMON_B = 'dddddddddddddddddddddddddddddddddddddddd';

$failures = 0;
$checks   = 0;

function check( $name, $ok, $detail = '' )
{
  global $failures, $checks;
  $checks++;
  if ( !$ok )
  {
    $failures++;
  }
  echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || $detail === '' ? '' : ": $detail" ) . "\n";
}

function remove_tree( $path )
{
  if ( is_dir( $path ) && !is_link( $path ) )
  {
    foreach ( scandir( $path ) as $entry )
    {
      if ( $entry !== '.' && $entry !== '..' )
      {
        remove_tree( $path . '/' . $entry );
      }
    }
    rmdir( $path );
  }
  else if ( file_exists( $path ) || is_link( $path ) )
  {
    unlink( $path );
  }
}

// A checkout on branch main at $commit, as a loose ref.
function make_checkout( $dir, $commit )
{
  @mkdir( $dir . '/.git/refs/heads', 0777, true );
  @mkdir( $dir . '/js', 0777, true );
  file_put_contents( $dir . '/.git/HEAD', "ref: refs/heads/main\n" );
  file_put_contents( $dir . '/.git/refs/heads/main', $commit . "\n" );
  file_put_contents( $dir . '/js/main.js', '// main' );
}

function key_of( $url )
{
  return preg_match( '/\?v=([0-9a-f]{12})$/', $url, $m ) ? $m[1] : null;
}

// A new secret path per case, since the key is computed once per request.
function secret( $content = "[db]\npassword = host-only\n" )
{
  global $root;
  static $n = 0;
  $path = $root . '/secret-' . ( ++$n ) . '.ini';
  file_put_contents( $path, $content );
  return $path;
}

$root   = sys_get_temp_dir() . '/asset-url-test-' . bin2hex( random_bytes( 6 ) );
$common = $root . '/common';
@mkdir( $common . '/css', 0777, true );
copy( dirname( __DIR__ ) . '/asset_url.php', $common . '/asset_url.php' );
file_put_contents( $common . '/css/common.css', 'body {}' );
make_checkout( $common, COMMON_A );
require_once $common . '/asset_url.php';

$page = $root . '/page';
make_checkout( $page, PAGE_A );

// The key hashes both commits with the host file and shows neither commit.
$s   = secret();
$url = us3lims_asset_url( 'js/main.js', $page, $s );
$expected = substr( hash( 'sha256', hash_file( 'sha256', $s ) . "\n" . PAGE_A . "\n" . COMMON_A ), 0, 12 );
check( 'key hashes both commits and the host file', key_of( $url ) === $expected, $url );
check( 'key shows no commit', strpos( $url, substr( PAGE_A, 0, 7 ) ) === false && strpos( $url, substr( COMMON_A, 0, 7 ) ) === false, $url );
check( 'common and page URLs share the key',
       key_of( us3lims_asset_url( '/common/css/common.css', $page, $s ) ) === key_of( $url ) );

// A pull that brings nothing new keeps the key.
check( 'same commits keep the key', key_of( us3lims_asset_url( 'js/main.js', $page, secret() ) ) === key_of( $url ) );

// A page pull, a common pull and another host each change it.
$other = $root . '/other';
make_checkout( $other, PAGE_B );
check( 'key changes with the page commit', key_of( us3lims_asset_url( 'js/main.js', $other, secret() ) ) !== key_of( $url ) );
check( 'key changes with the host file',
       key_of( us3lims_asset_url( 'js/main.js', $page, secret( "[db]\npassword = another-host\n" ) ) ) !== key_of( $url ) );
make_checkout( $common, COMMON_B );
check( 'key changes with the common commit', key_of( us3lims_asset_url( 'js/main.js', $page, secret() ) ) !== key_of( $url ) );
make_checkout( $common, COMMON_A );

// Ways a checkout records its commit.
$packed = $root . '/packed';
make_checkout( $packed, PAGE_A );
unlink( $packed . '/.git/refs/heads/main' );
file_put_contents( $packed . '/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n" . PAGE_A . " refs/heads/main\n" );
check( 'reads packed refs', us3lims_git_commit( $packed ) === PAGE_A );

$detached = $root . '/detached';
make_checkout( $detached, PAGE_A );
file_put_contents( $detached . '/.git/HEAD', PAGE_B . "\n" );
check( 'reads a detached HEAD', us3lims_git_commit( $detached ) === PAGE_B );

$tree = $root . '/tree';
@mkdir( $tree );
@mkdir( $page . '/.git/worktrees/tree', 0777, true );
file_put_contents( $tree . '/.git', 'gitdir: ' . $page . "/.git/worktrees/tree\n" );
file_put_contents( $page . '/.git/worktrees/tree/HEAD', "ref: refs/heads/main\n" );
file_put_contents( $page . '/.git/worktrees/tree/commondir', "../..\n" );
check( 'reads a worktree', us3lims_git_commit( $tree ) === PAGE_A );

// Fallbacks.
$plain = $root . '/plain';
@mkdir( $plain . '/js', 0777, true );
file_put_contents( $plain . '/js/main.js', '// main' );
touch( $plain . '/js/main.js', 1700000000 );
check( 'no .git uses the modification time', us3lims_asset_url( 'js/main.js', $plain, secret() ) === 'js/main.js?v=1700000000' );
touch( $common . '/css/common.css', 1700000001 );
check( 'no host file uses the modification time',
       us3lims_asset_url( '/common/css/common.css', $page, $root . '/missing.ini' ) === '/common/css/common.css?v=1700000001' );
check( 'missing file without a key is unchanged', us3lims_asset_url( 'js/absent.js', $plain, secret() ) === 'js/absent.js' );

// URL forms.
check( 'a query gets another parameter',
       (bool) preg_match( '/^js\/main\.js\?a=1&v=[0-9a-f]{12}$/', us3lims_asset_url( 'js/main.js?a=1', $page, $s ) ) );
foreach ( array( 'https://example.org/x.js', '//cdn.example.org/x.js', '/elsewhere/x.css' ) as $u )
{
  check( "unchanged: $u", us3lims_asset_url( $u, $page, $s ) === $u );
}

remove_tree( $root );

// Checkouts to scan.
$tag = '/<(?:script|link)\b[^>]*\b(?:src|href)\s*=\s*["\']([^"\'$<{]+\.(?:js|css))(?:\?[^"\']*)?["\']/i';
foreach ( array_slice( $argv, 1 ) as $dir )
{
  $dir = rtrim( $dir, '/' );
  if ( !is_dir( $dir ) )
  {
    check( "scan $dir", false, 'not a directory' );
    continue;
  }
  $untagged = array();
  $handkeys = array();
  $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
  foreach ( $it as $file )
  {
    $rel = substr( $file->getPathname(), strlen( $dir ) + 1 );
    // Instances live under webinfo's checkout; each is scanned on its own.
    if ( !$file->isFile() || substr( $rel, -4 ) !== '.php' || preg_match( '#(^|/)(\.git|vendor|node_modules|tests|uslims3_[^/]*)/#', $rel ) )
    {
      continue;
    }
    $text = (string) file_get_contents( $file->getPathname() );
    if ( preg_match_all( $tag, $text, $m ) )
    {
      foreach ( $m[1] as $u )
      {
        if ( !preg_match( '#^(https?:)?//#i', $u ) )
        {
          $untagged[] = "$rel: $u";
        }
      }
    }
    if ( preg_match_all( '/\.(?:js|css)\?v=[0-9a-f]+/i', $text, $m ) )
    {
      foreach ( $m[0] as $hit )
      {
        $handkeys[] = "$rel: $hit";
      }
    }
  }
  check( "$dir: every CSS and JS tag carries the key", $untagged === array(), implode( ', ', $untagged ) );
  check( "$dir: no hand-typed keys", $handkeys === array(), implode( ', ', $handkeys ) );
  if ( is_file( $dir . '/header.php' ) )
  {
    $text = (string) file_get_contents( $dir . '/header.php' );
    $u = strpos( $text, "'/common/css/utilities.css'" );
    $c = strpos( $text, "'/common/css/common.css'" );
    check( "$dir: header links utilities.css before common.css", $u !== false && $c !== false && $u < $c );
  }
}

echo ( $failures === 0 ? 'OK' : 'FAILED' ) . " ($checks checks, $failures failed)\n";
exit( $failures === 0 ? 0 : 1 );
