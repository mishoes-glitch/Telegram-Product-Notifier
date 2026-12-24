<?php
/*
Plugin Name: Telegram Product Notifier
Description: Отправляет сообщения и изображения в Telegram-канал при публикации товаров. ТЕСТ ОБНОВЛЕНИЯ.
Version: 1.0.1
Author: mishoes-glitch
Plugin URI: https://github.com/mishoes-glitch/Telegram-Product-Notifier
Update URI: https://github.com/mishoes-glitch/Telegram-Product-Notifier
Text Domain: telegram-product-notifier
*/

if (!defined('ABSPATH')) {
    exit;
}

// Подключаем классы
require_once plugin_dir_path(__FILE__) . 'includes/class-tpn-logger.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-tpn-telegram-api.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-tpn-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-tpn-bulk-actions.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-tpn-updater.php';
new TPN_GitHub_Updater(__FILE__);

// Добавляем кастомный cron-интервал "каждую минуту"
add_filter('cron_schedules', 'tpn_add_cron_interval');
function tpn_add_cron_interval($schedules) {
    $schedules['every_minute'] = array(
        'interval' => 60, // 60 секунд
        'display'  => __('Every Minute', 'telegram-product-notifier'),
    );
    return $schedules;
}

// Инициализация плагина
function tpn_init() {
    $logger = new TPN_Logger();
    $telegram_api = new TPN_Telegram_API($logger);
    $settings = new TPN_Settings($telegram_api, $logger);
    $bulk_actions = new TPN_Bulk_Actions($telegram_api, $logger);

    // Подключаем хук для cron-события
    //add_action('tpn_process_queue', array($bulk_actions, 'process_queue_cron'));

    // Убираем все автоматические хуки
}
add_action('plugins_loaded', 'tpn_init');

// Активация плагина: регистрируем cron
//register_activation_hook(__FILE__, 'tpn_activate_cron');
function tpn_activate_cron() {
    if (!wp_next_scheduled('tpn_process_queue')) {
        wp_schedule_event(time(), 'every_minute', 'tpn_process_queue');
    }
}

// Деактивация плагина: снимаем cron
//register_deactivation_hook(__FILE__, 'tpn_deactivate_cron');
function tpn_deactivate_cron() {
    $timestamp = wp_next_scheduled('tpn_process_queue');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'tpn_process_queue');
    }
}
