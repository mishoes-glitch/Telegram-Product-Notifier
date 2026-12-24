<?php
if (!defined('ABSPATH')) {
    exit;
}
class TPN_Logger {
    private $log_file;

    public function __construct() {
    $this->log_file = WP_CONTENT_DIR . '/tpn.log';
	}

    public function log($message) {
        $timestamp = date('Y-m-d H:i:s');
        $log_message = "[{$timestamp}] {$message}\n";
        file_put_contents($this->log_file, $log_message, FILE_APPEND | LOCK_EX);
    }
}