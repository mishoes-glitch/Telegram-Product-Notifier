<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Удаляем настройки плагина
delete_option('tpn_bot_token');
delete_option('tpn_channel_id');
delete_option('tpn_message_template');

// Удаляем лог-файл
$log_file = WP_CONTENT_DIR . '/tpn-log.txt';
if (file_exists($log_file)) {
    unlink($log_file);
}