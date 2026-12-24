<?php
if (!defined('ABSPATH')) exit;

class TPN_Telegram_API {
    private $logger;
    public function __construct($logger) { $this->logger = $logger; }

    public function send_telegram_message($message, $image_urls = array(), $post_id = null) {
        $bot_token = get_option('tpn_bot_token');
        $channel_id = get_option('tpn_channel_id');
        $test_mode = get_option('tpn_test_mode', 0);
        $edit_messages = get_option('tpn_edit_messages', 0);

        if (empty($bot_token)) return new WP_Error('missing_bot_token', 'Токен бота не указан.');
        if ($test_mode) {
            $admin_id = get_option('tpn_admin_id');
            if (empty($admin_id)) return new WP_Error('missing_admin_id', 'ID администратора не указан.');
            $channel_id = $admin_id;
        } elseif (empty($channel_id)) {
            return new WP_Error('missing_channel_id', 'ID канала не указан.');
        }
        if (empty($image_urls)) return new WP_Error('no_image', 'У товара нет изображений.');

        // Редактирование существующего сообщения
        $existing_ids = get_post_meta($post_id, '_tpn_telegram_message_id', true);
        if (!empty($existing_ids) && $edit_messages) {
            return $this->edit_telegram_message($existing_ids, $message, $post_id);
        }

        // Скачиваем фото локально (обход блокировок домена)
        $temp_file = $this->download_image_to_temp($image_urls[0]);
        if (!$temp_file) return new WP_Error('image_download_failed', 'Не удалось скачать изображение.');

        // Отправляем СТРОГО ФОТО + ТЕКСТ через cURL
        $url = "https://api.telegram.org/bot{$bot_token}/sendPhoto";
        $args = [
            'chat_id' => $channel_id,
            'caption' => $message,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'photo' => new CURLFile($temp_file, 'image/jpeg', 'photo.jpg')
        ];

        $result = $this->send_via_curl($url, $args);
        @unlink($temp_file); // Удаляем временный файл

        if (is_wp_error($result)) return $result;

        $body = json_decode($result, true);
        if (!empty($body['ok'])) {
            $msg_id = $body['result']['message_id'];
            if ($post_id) update_post_meta($post_id, '_tpn_telegram_message_id', $msg_id);
            $this->logger->log("Отправлено (фото+текст). ID: {$msg_id} для товара {$post_id}");
            return $msg_id;
        }
        return new WP_Error('telegram_api_error', $body['description'] ?? 'Ошибка API');
    }

    // 🔥 Скачивание изображения
    private function download_image_to_temp($image_url) {
        $temp_dir = sys_get_temp_dir() . '/tpn_uploads';
        if (!file_exists($temp_dir)) wp_mkdir_p($temp_dir);
        $file = $temp_dir . '/photo_' . md5($image_url . time()) . '.jpg';

        $res = wp_remote_get($image_url, ['timeout' => 20, 'redirection' => 5, 'sslverify' => false]);
        if (is_wp_error($res)) return false;
        $body = wp_remote_retrieve_body($res);
        if (empty($body)) return false;

        file_put_contents($file, $body);
        return file_exists($file) && filesize($file) > 0 ? $file : false;
    }

    // 🔥 Нативный cURL для отправки (гарантирует передачу файла)
    private function send_via_curl($url, $post_fields) {
        if (!function_exists('curl_init')) {
            return new WP_Error('no_curl', 'Модуль cURL не установлен на сервере.');
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        
        // Если настроен прокси (опционально для обхода блокировок)
        $proxy = get_option('tpn_http_proxy');
        if ($proxy) curl_setopt($ch, CURLOPT_PROXY, $proxy);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($error) return new WP_Error('curl_error', $error);
        
        $body = json_decode($response, true);
        if (isset($body['error_code']) && $body['error_code'] === 429) {
             $retry = !empty($body['parameters']['retry_after']) ? (int)$body['parameters']['retry_after'] : 5;
             return new WP_Error('telegram_429', 'Too Many Requests', ['retry_after' => $retry]);
        }
        
        if ($http_code !== 200 || empty($body['ok'])) {
             return new WP_Error('telegram_api_error', $body['description'] ?? 'HTTP Error ' . $http_code);
        }
        return $response;
    }

    public function edit_telegram_message($message_ids, $message, $post_id = null) {
        $ids = explode(',', $message_ids);
        $text_id = end($ids);
        $bot_token = get_option('tpn_bot_token');
        $channel_id = get_option('tpn_channel_id');
        $test_mode = get_option('tpn_test_mode', 0);
        if (empty($bot_token)) return;
        if ($test_mode) {
            $admin_id = get_option('tpn_admin_id');
            if (empty($admin_id)) return;
            $channel_id = $admin_id;
        } elseif (empty($channel_id)) return;

        $url = "https://api.telegram.org/bot{$bot_token}/editMessageText";
        $args = [
            'body' => [
                'chat_id' => $channel_id, 'message_id' => $text_id, 'text' => $message,
                'parse_mode' => 'HTML', 'disable_web_page_preview' => true
            ],
            'timeout' => 20, 'sslverify' => false
        ];
        $res = wp_remote_post($url, $args);
        if (is_wp_error($res)) $this->logger->log("Ошибка редактирования: " . $res->get_error_message());
        else {
            $b = json_decode(wp_remote_retrieve_body($res), true);
            if (!empty($b['ok'])) $this->logger->log("Сообщение ID {$text_id} отредактировано.");
            else $this->logger->log("Ошибка редактирования: " . ($b['description'] ?? 'unknown'));
        }
    }

    public function delete_telegram_message($message_ids) {
        $ids = explode(',', $message_ids);
        $bot_token = get_option('tpn_bot_token');
        $channel_id = get_option('tpn_channel_id');
        $test_mode = get_option('tpn_test_mode', 0);
        if (empty($bot_token)) return;
        if ($test_mode) {
            $admin_id = get_option('tpn_admin_id');
            if (empty($admin_id)) return;
            $channel_id = $admin_id;
        } elseif (empty($channel_id)) return;

        foreach ($ids as $mid) {
            $mid = trim($mid); if (empty($mid)) continue;
            $url = "https://api.telegram.org/bot{$bot_token}/deleteMessage";
            $res = wp_remote_post($url, ['body' => ['chat_id' => $channel_id, 'message_id' => $mid], 'timeout' => 10, 'sslverify' => false]);
            if (is_wp_error($res)) $this->logger->log("Ошибка удаления ID {$mid}: " . $res->get_error_message());
            else {
                $b = json_decode(wp_remote_retrieve_body($res), true);
                if (!empty($b['ok'])) $this->logger->log("Удалено ID {$mid}");
                else $this->logger->log("Не удалено ID {$mid}. Ответ: " . print_r($b, true));
            }
        }
    }
}