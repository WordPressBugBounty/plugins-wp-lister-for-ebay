<?php

if ( ! class_exists('WPL_Logger') ) :

class WPL_Logger{

	var $file;
	var $file_prev;
	var $strdate;
	var $level = array('debug'=>7,'info'=>6,'notice'=>5,'warn'=>4,'critical'=>3,'error'=>2);
	var $log_dir;

	var $timer_start      = array();
	var $accumulated_time = array();

	function __construct($file = false){

		if ( ! defined('WPLISTER_DEBUG') ) return;

		// build logfile path
		$uploads = wp_upload_dir();
		$uploaddir = $uploads['basedir'];
		$logdir = $uploaddir . '/wp-lister/logs';

        $this->log_dir  = $logdir;

		if ( WPLISTER_DEBUG == '' ) {

			// remove logfile when logging is disabled
            $this->deleteLogs();


		} else {
			$rotated = false;

			if ( $file ) {
				$this->file = $file;
			} else {
				// make sure logfile exists
				if ( !is_dir($logdir) ) mkdir($logdir);
				$this->protectLogDir();

				// The file names carry a random key that is stored in the options table. They used
				// to be just the date (2026-11-28.log) below the public uploads folder, and the
				// .htaccess written by protectLogDir() only works on Apache: on nginx anyone who
				// knew the plugin could download /wp-content/uploads/wp-lister/logs/<date>.log -
				// buyer names and addresses, order and listing data, admin request URLs.
				$key     = self::getFileKey();
				$logfile = $logdir.'/'. date( 'Y-m-d' ) .'-'. $key .'.log';
				$oldfile = $logdir.'/wplister-old-'. $key .'.log';
				$legacy  = $this->renameLegacyLogFiles( $key );

				// cap a single day's logfile. 78d70f63e swapped size rotation for
				// date-based files plus delete_old_logs(), which bounds how *many*
				// files we keep but not how *big* one of them gets - a store left
				// on debug grows one file without limit.
				$max_size = apply_filters( 'wplister_log_max_filesize', 50*1024*1024 );
				if ( $max_size && file_exists($logfile) && filesize($logfile) > $max_size ) {
					if ( file_exists($oldfile) ) @unlink( $oldfile );
					$rotated = @rename( $logfile, $oldfile );
				}

				//if ( !file_exists($logfile) ) touch($logfile);
				if ( !file_exists($logfile) ) file_put_contents( $logfile, '' );
				$this->file      = $logfile;
			}
			$this->strdate = 'Y/m/d H:i:s';
			if ( ! empty( $legacy['renamed'] ) || ! empty( $legacy['deleted'] ) ) {
				$this->info( 'Log files with a date as name: ' . $legacy['renamed'] . ' renamed, ' . $legacy['deleted'] . ' deleted' );
			}

			// a logfile that starts mid-sentence is a support trap - say why it does
			if ( $rotated ) {
				$this->info( '*** Logfile exceeded the size limit and was rotated to '. basename( $oldfile ) .' - that file is removed by the next daily cleanup run.' );
			}
			// $this->debug('Start Session:'.print_r($_SERVER,1));

			$action = isset( $_REQUEST['action'] ) ? sanitize_key($_REQUEST['action']) : '';
			if ( $action == 'heartbeat' ) return;
			if ( $action == 'wpla_tail_log' ) return;
			if ( $action == 'wple_tail_log' ) return;
			if ( $action == 'wplister_tail_log' ) return;

			// $this->debug('Start Session:'.print_r($_SERVER,1));
			// only log request for admin pages or post requests
			if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && $_SERVER['REQUEST_METHOD'] == 'POST' ) || is_admin() ) {
				$this->info( 
					$_SERVER['REQUEST_METHOD'] . ': ' . 
					wple_log_excerpt( preg_replace( '/(consumer_(?:key|secret)=)[^&]*/i', '$1...', (string) $_SERVER['QUERY_STRING'] ), 2000 ) . ' - ' . 
					( isset( $_POST['action'] ) ? sanitize_key($_POST['action']) : '' ) .' - '. 
					( isset( $_POST['do']     ) ? sanitize_key($_POST['do'])     : '' )  
				);
			}

		}

	} // __contruct()

	function log($level=debug,$msg=false){
		//If debug is not on, then don't log
		if(defined('WPLISTER_DEBUG')){
			if(WPLISTER_DEBUG >= $this->level[$level]){
				return error_log('['.gmdate($this->strdate).'] '.strtoupper($level).' '.$msg."\n",3,$this->file);
			}
		}
	}

	function debug($msg=false){
		return $this->log('debug',$msg);
	}

	function info($msg=false){
		return $this->log('info',$msg);
	}

	function notice($msg=false){
		return $this->log('notice',$msg);
	}

	function warn($msg=false){
		return $this->log('warn',$msg);
	}

	function critical($msg=false){
		return $this->log('critical',$msg);
	}

	function error($msg=false){
        // Log errors to WC_Logger, which does not exist while WooCommerce is switched off
        $logger = class_exists( 'WC_Logger' ) ? new WC_Logger() : null;
        if ( $logger && is_callable( array( $logger, 'error') ) ) {
            $log = $msg;
            if ( !is_scalar( $msg ) ) {
                $log = print_r( $msg,1 );
            }

            $logger->error( $log, array(
                'source'  => 'WPLE',
            ) );
        }

		return $this->log('error',$msg);
	}


	function start($key){
		$this->timer_start[$key] = microtime(true) * 1000;
	}

	function logTime($key){
		$now  = microtime(true) * 1000;
		$msec = round( $now - $this->timer_start[$key], 3 );
		$this->debug("*** It took $msec ms to process '$key'");
	}

	function startTimer($key){
		$this->timer_start[$key] = microtime(true) * 1000;
	}
	function endTimer($key){
		$now  = microtime(true) * 1000;
		$msec = $now - $this->timer_start[$key];
		if ( ! isset( $this->accumulated_time[$key] ) ) $this->accumulated_time[$key] = 0;
		$this->accumulated_time[$key] += $msec;
	}
	function logSpentTime($key){
		if ( ! isset( $this->accumulated_time[$key] ) ) return;
		$msec = round( $this->accumulated_time[$key], 3 );
		$this->debug("*** I spent $msec ms in total to '$key'");
	}

	/**
	 * Random part of the log file names, created once per site.
	 * Not wp_hash(): the logger can be constructed before pluggable.php is loaded.
	 *
	 * @return string 24 hex characters
	 */
	public static function getFileKey() {
		$key = get_option( 'wple_log_file_key' );

		if ( ! is_string( $key ) || ! preg_match( '/^[0-9a-f]{24}$/', $key ) ) {
			try {
				$key = bin2hex( random_bytes( 12 ) );
			} catch ( Exception $e ) {
				$key = substr( hash( 'sha256', uniqid( (string) mt_rand(), true ) . microtime() ), 0, 24 );
			}
			update_option( 'wple_log_file_key', $key );
		}

		return $key;
	}

	/**
	 * Give log files written by older versions (2026-11-28.log, wplister-old.log) their keyed
	 * name, so the guessable ones do not stay downloadable until the daily cleanup removes them.
	 *
	 * @return array number of files: renamed, deleted
	 */
	private function renameLegacyLogFiles( $key ) {
		$legacy = glob( $this->log_dir . '/[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].log' );
		if ( ! is_array( $legacy ) ) $legacy = array();
		if ( file_exists( $this->log_dir . '/wplister-old.log' ) ) $legacy[] = $this->log_dir . '/wplister-old.log';

		$count = array( 'renamed' => 0, 'deleted' => 0 );
		foreach ( $legacy as $file ) {
			if ( is_link( $file ) || ! is_file( $file ) ) continue;
			$base   = basename( $file, '.log' );
			$target = $this->log_dir . '/' . $base . '-' . $key . '.log';

			// today's keyed file may exist already - never overwrite it, keep the old content next to it
			if ( file_exists( $target ) ) {
				$target = $this->log_dir . '/' . $base . '-' . $key . '-older.log';
			}

			// not moved (a parallel request was faster, or the target is taken as well):
			// a guessable log file must not stay where it is
			if ( file_exists( $target ) || ! @rename( $file, $target ) ) {
				if ( file_exists( $file ) && @unlink( $file ) ) $count['deleted']++;
			} else {
				$count['renamed']++;
			}
		}
		return $count;
	}

	/**
	 * Delete the log files of very old versions, whatever the log setting is, and stop directory
	 * listings of uploads/wp-lister/.
	 * No .htaccess here: eBay buyers load the files of the listing templates from below this folder.
	 */
	public static function removeOldLogs() {
		$uploads = wp_upload_dir( null, false );
		$dir     = $uploads['basedir'] . '/wp-lister';
		if ( is_link( $dir ) || ! is_dir( $dir ) ) return;

		$deleted = 0;
		$failed  = 0;
		foreach ( array( 'wplister.log', 'wplister-old.log' ) as $name ) {
			$file = $dir . '/' . $name;
			if ( is_link( $file ) || ! is_file( $file ) ) continue;
			if ( @unlink( $file ) ) $deleted++; else $failed++;
		}
		if ( $deleted || $failed ) {
			WPLE()->logger->info( "Log files of old versions: $deleted deleted" . ( $failed ? ", $failed could not be deleted" : '' ) );
		}

		foreach ( array( 'index.php' => "<?php // Silence is golden.\n", 'index.html' => '' ) as $name => $content ) {
			$file = $dir . '/' . $name;
			if ( ! file_exists( $file ) && ! is_link( $file ) ) @file_put_contents( $file, $content );
		}
	}

	// once after every update, on the first request of the site - of each site in a multisite
	public static function removeOldLogsOnUpdate() {
		if ( get_option( 'wple_old_logs_removed' ) === WPLE_PLUGIN_VERSION ) return;

		self::removeOldLogs();
		update_option( 'wple_old_logs_removed', WPLE_PLUGIN_VERSION );
	}

    public function delete_old_logs( $days_to_keep ) {
	    $this->info( 'Running delete_old_logs ('. $days_to_keep .' days)' );
	    $files = glob( $this->log_dir .'/*.log' );
	    $now_ts  = time();

	    foreach ( $files as $file ) {
	        // file names start with the date: 2026-11-28-<key>.log (2026-11-28.log before 3.8.21).
	        // Anything else (the rotated wplister-old-<key>.log) has no date and counts as old.
	        $date = substr( basename( $file ), 0, 10 );
	        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) $date = '1970-01-01';
	        $age = ( $now_ts - strtotime( $date ) ) / 86400;

	        if ( $date && $age > $days_to_keep ) {
	            unlink( $file );
	            $this->info( 'Deleted logfile '. $file );
            }
        }
    }

	// custom call stack trace
	// usage: WPLE()->logger->callStack( debug_backtrace() );
    function callStack($stacktrace) {
        $this->info( str_repeat("=", 50) );
        $i = 1;
        foreach($stacktrace as $node) {
            $this->info( "$i. ".basename($node['file']) .":" .$node['function'] ."(" .$node['line'].")" );
            $i++;
        }
        $this->info( str_repeat("=", 50) );
    }

	// keep the log directory out of reach on Apache, and stop directory listings everywhere
	private function protectLogDir() {
		if ( ! is_dir( $this->log_dir ) ) return;

		$htaccess = $this->log_dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "deny from all\n" );
		}

		$index = $this->log_dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php // Silence is golden.\n" );
		}
	}

    private function deleteLogs( $delete_dir = false ) {
        $files = glob( $this->log_dir . '/*.log', GLOB_MARK );
        foreach ( $files as $file ) {
            @unlink( $file );
        }

        if ( $delete_dir ) {
            // the guards written by protectLogDir() would otherwise make rmdir() fail
            foreach ( array( '/.htaccess', '/index.php' ) as $guard ) {
                if ( file_exists( $this->log_dir . $guard ) ) @unlink( $this->log_dir . $guard );
            }
            rmdir( $this->log_dir );
        }
    }

}

endif;
