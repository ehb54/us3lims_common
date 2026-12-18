<?php
/*
 * asset_url.php
 *
 * Adds a version key to our CSS and JS URLs so browsers fetch them again after
 * an update and keep their cached copies otherwise.
 *
 * The key hashes the commits checked out in the page's own checkout and in
 * common, together with this host's .us3lims.ini, so the URL does not reveal
 * which commit a host runs. Without a readable checkout or .us3lims.ini the
 * file's modification time is the key.
 */

if ( !function_exists( 'us3lims_asset_url' ) )
{
  /**
   * The commit checked out in $dir, read from .git without running git, or
   * null when it cannot be read.
   */
  function us3lims_git_commit( $dir )
  {
    $dir    = rtrim( $dir, '/' );
    $dotgit = $dir . '/.git';
    if ( is_file( $dotgit ) )
    {
      // A worktree or submodule: ".git" names the real git directory.
      $line = @file_get_contents( $dotgit );
      if ( $line === false || !preg_match( '/^gitdir:\s*(.+?)\s*$/m', $line, $m ) )
      {
        return null;
      }
      $gitdir = $m[1][0] === '/' ? $m[1] : $dir . '/' . $m[1];
    }
    else if ( is_dir( $dotgit ) )
    {
      $gitdir = $dotgit;
    }
    else
    {
      return null;
    }

    $head = @file_get_contents( $gitdir . '/HEAD' );
    if ( $head === false )
    {
      return null;
    }
    $head = trim( $head );
    if ( preg_match( '/^[0-9a-f]{40}$/', $head ) )
    {
      return $head;
    }
    if ( !preg_match( '#^ref:\s*(refs/\S+)$#', $head, $m ) )
    {
      return null;
    }
    $ref = $m[1];

    // A worktree keeps its branches in the main repository's git directory.
    $shared = $gitdir;
    $common = @file_get_contents( $gitdir . '/commondir' );
    if ( $common !== false )
    {
      $common = trim( $common );
      $shared = $common[0] === '/' ? $common : $gitdir . '/' . $common;
    }

    foreach ( array( $gitdir, $shared ) as $base )
    {
      $loose = @file_get_contents( $base . '/' . $ref );
      if ( $loose !== false && preg_match( '/^[0-9a-f]{40}$/', trim( $loose ) ) )
      {
        return trim( $loose );
      }
    }

    $packed = @file( $shared . '/packed-refs', FILE_IGNORE_NEW_LINES );
    foreach ( $packed === false ? array() : $packed as $line )
    {
      if ( preg_match( '/^([0-9a-f]{40}) (\S+)$/', $line, $m ) && $m[2] === $ref )
      {
        return $m[1];
      }
    }
    return null;
  }

  /**
   * The version key for pages served from $checkout_dir, or null when the
   * commits or the host's .us3lims.ini cannot be read.
   */
  function us3lims_asset_key( $checkout_dir, $secret_file = null )
  {
    static $keys = array();

    if ( $secret_file === null )
    {
      global $cfgfile;
      $secret_file = isset( $cfgfile ) ? $cfgfile : null;
    }
    $id = $checkout_dir . "\n" . $secret_file;
    if ( array_key_exists( $id, $keys ) )
    {
      return $keys[ $id ];
    }

    $page   = us3lims_git_commit( $checkout_dir );
    $common = us3lims_git_commit( __DIR__ );
    $secret = $secret_file !== null && is_readable( $secret_file ) ? @hash_file( 'sha256', $secret_file ) : false;

    $keys[ $id ] = ( $page === null || $common === null || $secret === false )
      ? null
      : substr( hash( 'sha256', $secret . "\n" . $page . "\n" . $common ), 0, 12 );
    return $keys[ $id ];
  }

  /**
   * $url with the version key appended. $url is relative to $checkout_dir
   * (js/main.js) or under /common/; anything else is returned unchanged.
   */
  function us3lims_asset_url( $url, $checkout_dir, $secret_file = null )
  {
    $path = parse_url( $url, PHP_URL_PATH );
    if ( !is_string( $path ) || $path === '' || preg_match( '#^([a-z][a-z0-9+.-]*:|//)#i', $url ) )
    {
      return $url;
    }

    if ( strpos( $path, '/common/' ) === 0 )
    {
      $file = __DIR__ . '/' . substr( $path, strlen( '/common/' ) );
    }
    else if ( $path[0] !== '/' )
    {
      $file = rtrim( $checkout_dir, '/' ) . '/' . $path;
    }
    else
    {
      return $url;
    }

    $key = us3lims_asset_key( $checkout_dir, $secret_file );
    if ( $key === null )
    {
      $mtime = @filemtime( $file );
      if ( $mtime === false )
      {
        return $url;
      }
      $key = (string) $mtime;
    }
    return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . 'v=' . $key;
  }
}
