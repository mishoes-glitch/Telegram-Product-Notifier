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
}
