<?php
if (!defined('ABSPATH')) {
    exit;
}

class TPN_Settings {
    private $telegram_api;
    private $logger;

    public function __construct($telegram_api, $logger) {
        $this->telegram_api = $telegram_api;
        $this->logger = $logger;

        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));

        // Добавляем страницу для отправки кастомных сообщений
        add_action('admin_menu', array($this, 'add_custom_message_page'));
    }

    public function add_admin_menu() {
    add_submenu_page(
        'tpn-queue', // Привязка к новому главному меню
        'Настройки',
        'Настройки',
        'manage_options',
        'tpn-settings',
        array($this, 'admin_page')
    );
}

    public function admin_page() {
    ?>
    <div class="wrap tpn-settings-wrap">
        <h1>Настройки Telegram Product Notifier</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('tpn_options_group');
            do_settings_sections('tpn_options_group');
            ?>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Токен бота Telegram</th>
                    <td>
                        <input type="text" name="tpn_bot_token" value="<?php echo esc_attr(get_option('tpn_bot_token')); ?>" class="regular-text" />
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">ID канала Telegram</th>
                    <td>
                        <input type="text" name="tpn_channel_id" value="<?php echo esc_attr(get_option('tpn_channel_id')); ?>" class="regular-text" />
                        <p class="description">Пример: @channelname или -1001234567890</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">ID администратора Telegram</th>
                    <td>
                        <input type="text" name="tpn_admin_id" value="<?php echo esc_attr(get_option('tpn_admin_id')); ?>" class="regular-text" />
                        <p class="description">Ваш ID в Telegram для тестового режима.</p>
                    </td>
                </tr>
                <tr valign="top">
    <th scope="row">Шаблон для статуса "В наличии"</th>
    <td>
        <textarea name="tpn_message_template_instock" rows="5" class="large-text"><?php echo esc_textarea(get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>\n\n<b>Название:</b> {name}\n<b>Описание:</b> {description}\n<b>Цена:</b> {price}\n<b>Складской статус:</b> {stock_status}\n<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>")); ?></textarea>
        <p class="description">
            Используйте плейсхолдеры: <code>{name}</code>, <code>{description}</code>, <code>{price}</code>, <code>{url}</code>, <code>{stock_status}</code>.
        </p>
    </td>
</tr>
<tr valign="top">
    <th scope="row">Шаблон для статуса "Под заказ"</th>
    <td>
        <textarea name="tpn_message_template_onbackorder" rows="5" class="large-text"><?php echo esc_textarea(get_option('tpn_message_template_onbackorder', "🎉 <b>Товар под заказ!</b>\n\n<b>Название:</b> {name}\n<b>Описание:</b> {description}\n<b>Цена:</b> {price}\n<b>Складской статус:</b> {stock_status}\n<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>")); ?></textarea>
        <p class="description">
            Используйте плейсхолдеры: <code>{name}</code>, <code>{description}</code>, <code>{price}</code>, <code>{url}</code>, <code>{stock_status}</code>.
        </p>
    </td>
</tr>
<tr valign="top">
    <th scope="row">Шаблон для статуса "Нет в наличии"</th>
    <td>
        <textarea name="tpn_message_template_outofstock" rows="5" class="large-text"><?php echo esc_textarea(get_option('tpn_message_template_outofstock', "🚫 <b>Товар временно отсутствует</b>\n\n<b>Название:</b> {name}\n<b>Описание:</b> {description}\n<b>Цена:</b> {price}\n<b>Складской статус:</b> {stock_status}\n<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>")); ?></textarea>
        <p class="description">
            Используйте плейсхолдеры: <code>{name}</code>, <code>{description}</code>, <code>{price}</code>, <code>{url}</code>, <code>{stock_status}</code>.
        </p>
    </td>
</tr>
        <tr valign="top">
            <th scope="row">Шаблон для "Снова в наличии"</th>
            <td>
                <textarea name="tpn_message_template_back_in_stock" rows="5" class="large-text"><?php echo esc_textarea(get_option('tpn_message_template_back_in_stock', "🔄 <b>Снова в наличии!</b>
        <b>Название:</b> {name}
        <b>Описание:</b> {description}
        <b>Цена:</b> {price}
        <b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>")); ?></textarea>
                <p class="description">
                    Используйте плейсхолдеры: <code>{name}</code>, <code>{description}</code>, <code>{price}</code>, <code>{url}</code>.
                </p>
            </td>
        </tr>
                <tr valign="top">
                    <th scope="row">Тестовый режим</th>
                    <td>
                        <label>
                            <input type="checkbox" name="tpn_test_mode" value="1" <?php checked(get_option('tpn_test_mode'), 1); ?> />
                            Включить тестовый режим (сообщения будут отправляться только администратору)
                        </label>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">Редактировать существующие сообщения</th>
                    <td>
                        <label>
                            <input type="checkbox" name="tpn_edit_messages" value="1" <?php checked(get_option('tpn_edit_messages'), 1); ?> />
                            Включить редактирование существующих сообщений
                        </label>
                        <p class="description">Если включено, плагин будет редактировать сообщения в Telegram вместо отправки новых.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

    public function register_settings() {
        register_setting('tpn_options_group', 'tpn_bot_token', 'sanitize_text_field');
        register_setting('tpn_options_group', 'tpn_message_template_back_in_stock', 'wp_kses_post');
        register_setting('tpn_options_group', 'tpn_channel_id', 'sanitize_text_field');
        register_setting('tpn_options_group', 'tpn_admin_id', 'sanitize_text_field');
        register_setting('tpn_options_group', 'tpn_message_template', 'wp_kses_post');
        register_setting('tpn_options_group', 'tpn_test_mode', 'intval');
        register_setting('tpn_options_group', 'tpn_edit_messages', 'intval');
		register_setting('tpn_options_group', 'tpn_message_template_instock', 'wp_kses_post');
		register_setting('tpn_options_group', 'tpn_message_template_onbackorder', 'wp_kses_post');
		register_setting('tpn_options_group', 'tpn_message_template_outofstock', 'wp_kses_post');
    }

    // Добавляем страницу для отправки кастомных сообщений
    public function add_custom_message_page() {
    add_submenu_page(
        'tpn-queue', // Привязка к новому главному меню
        'Кастомное сообщение',
        'Кастомное сообщение',
        'manage_options',
        'tpn-custom-message',
        array($this, 'render_custom_message_page')
    );
}

    // Отображение страницы для отправки кастомных сообщений
    public function render_custom_message_page() {
        if (isset($_POST['tpn_custom_message'])) {
            $message = sanitize_textarea_field($_POST['tpn_custom_message']);
            if (!empty($message)) {
                $this->send_custom_message($message);
                echo '<div class="notice notice-success"><p>Сообщение успешно отправлено!</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>Сообщение не может быть пустым.</p></div>';
            }
        }

        echo '<div class="wrap">';
        echo '<h1>Отправить кастомное сообщение</h1>';
        echo '<form method="post" action="">';
        echo '<textarea name="tpn_custom_message" rows="5" class="large-text" placeholder="Введите ваше сообщение..."></textarea>';
        echo '<p class="description">Поддерживается Markdown: <code>**жирный**</code>, <code>*курсив*</code>, <code>[ссылка](URL)</code>.</p>';
        echo '<p><input type="submit" class="button button-primary" value="Отправить"></p>';
        echo '</form>';
        echo '</div>';
    }

    // Отправка кастомного сообщения
    private function send_custom_message($message) {
        $bot_token = get_option('tpn_bot_token');
        $channel_id = get_option('tpn_channel_id');
        $test_mode = get_option('tpn_test_mode', 0);

        if (empty($bot_token)) {
            $this->logger->log("Ошибка: Токен бота не указан.");
            return;
        }

        // Если включен тестовый режим, отправляем сообщение администратору
        if ($test_mode) {
            $admin_id = get_option('tpn_admin_id');
            if (empty($admin_id)) {
                $this->logger->log("Ошибка: ID администратора не указан в тестовом режиме.");
                return;
            }
            $channel_id = $admin_id;
        } elseif (empty($channel_id)) {
            $this->logger->log("Ошибка: ID канала не указан.");
            return;
        }

        // Отправляем текстовое сообщение
        $url = "https://api.telegram.org/bot{$bot_token}/sendMessage";
        $args = array(
            'body' => array(
                'chat_id' => $channel_id,
                'text' => $message,
                'parse_mode' => 'Markdown', // Используем Markdown для форматирования
                'disable_web_page_preview' => true // Отключаем превью URL
            )
        );

        $response = wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            $this->logger->log("Ошибка при отправке кастомного сообщения: " . $response->get_error_message());
        } else {
            $response_body = json_decode(wp_remote_retrieve_body($response), true);
            if (isset($response_body['ok']) && $response_body['ok'] === true) {
                $this->logger->log("Кастомное сообщение успешно отправлено в Telegram.");
            } else {
                $this->logger->log("Ошибка: Не удалось отправить кастомное сообщение. Ответ сервера: " . print_r($response_body, true));
            }
        }
    }
}
