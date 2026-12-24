<?php
if (!defined('ABSPATH')) {
    exit;
}

class TPN_Bulk_Actions {
    private $telegram_api;
    private $logger;

    public function __construct($telegram_api, $logger) {
        $this->telegram_api = $telegram_api;
        $this->logger = $logger;

        // Добавляем кнопку и скрипты
        add_action('admin_footer-edit.php', array($this, 'add_custom_bulk_action_button'));
        add_action('wp_ajax_publish_to_telegram', array($this, 'handle_ajax_request'));
        add_action('wp_ajax_publish_to_telegram_now', array($this, 'handle_publish_now_request'));
        add_action('wp_ajax_update_telegram_message', array($this, 'handle_update_request'));
        add_action('wp_ajax_clear_queue', array($this, 'handle_clear_queue_request'));

        // НОВЫЙ AJAX-обработчик для пошаговой обработки очереди
        add_action('wp_ajax_tpn_process_one_from_queue', array($this, 'handle_process_one_from_queue'));

        // Добавляем страницу для просмотра очереди
		add_action('admin_menu', array($this, 'add_admin_menu'), 9);

        // Добавляем колонку "Опубликован в Telegram"
        add_filter('manage_edit-product_columns', array($this, 'add_telegram_column'));
        add_action('manage_product_posts_custom_column', array($this, 'show_telegram_column_data'), 10, 2);

        // Делаем колонку сортируемой
        add_filter('manage_edit-product_sortable_columns', array($this, 'make_telegram_column_sortable'));
        add_action('pre_get_posts', array($this, 'handle_telegram_column_sorting'));

        // Добавляем стили для колонки
        add_action('admin_head', array($this, 'add_admin_styles'));

        // Добавляем хук для проверки изменения наличия товара
        add_action('woocommerce_product_set_stock_status', array($this, 'check_stock_status_change'), 10, 3);
        // Добавляем хуки для отслеживания изменения цены
        add_action('woocommerce_product_set_price', array($this, 'check_price_change'), 10, 2);
        add_action('woocommerce_product_set_sale_price', array($this, 'check_price_change'), 10, 2);
		
		add_action('tpn_process_queue_cron', array($this, 'process_queue_cron_fallback'));
		add_filter('cron_schedules', function($s) {
			$s['tpn_5sec'] = array('interval' => 5, 'display' => 'Каждые 5 сек (фон)');
			return $s;
		});
		if (!wp_next_scheduled('tpn_process_queue_cron')) {
			wp_schedule_event(time(), 'tpn_5sec', 'tpn_process_queue_cron');
		}
    }

    // Вспомогательный метод для форматирования цены
    private function format_price_for_telegram($product) {
    $currency = get_woocommerce_currency_symbol();
    $regular_price = (float) $product->get_regular_price();
    $sale_price = (float) $product->get_sale_price();

    // Форматируем цену без HTML и &nbsp;
    $format_price = function($price) use ($currency) {
        return number_format($price, 0, ',', ' ') . " {$currency}";
    };

    if (!empty($sale_price) && $sale_price > 0 && $sale_price !== $regular_price) {
        $regular = $format_price($regular_price);
        $sale = $format_price($sale_price);
        return "<s>{$regular}</s> {$sale}";
    }

    return $format_price($regular_price);
}

    // Вспомогательный метод для получения URL изображений
    private function get_product_image_urls($product) {
        $image_urls = [];
        $gallery_ids = $product->get_gallery_image_ids();
        foreach ($gallery_ids as $id) {
            $url = wp_get_attachment_image_url($id, 'full');
            if ($url) $image_urls[] = $url;
        }
        $main = wp_get_attachment_image_url($product->get_image_id(), 'full');
        if ($main) array_unshift($image_urls, $main);
        return $image_urls;
    }
	
	/**
	 * Очищает HTML от тегов, недопустимых в Telegram (parse_mode=HTML)
	 *
	 * @param string $html
	 * @return string
	 */
	private function sanitize_html_for_telegram($html) {
		// Удаляем все <span>, кроме <span class="tg-spoiler">
		$html = preg_replace('/<span(?!\s+class="tg-spoiler")[^>]*>(.*?)<\/span>/is', '$1', $html);

		// Разрешённые теги в Telegram HTML-режиме
		$allowed = array(
			'b'      => array(),
			'strong' => array(),
			'i'      => array(),
			'em'     => array(),
			'u'      => array(),
			'ins'    => array(),
			's'      => array(),
			'strike' => array(),
			'del'    => array(),
			'a'      => array('href' => array()),
			'code'   => array(),
			'pre'    => array(),
			'span'   => array('class' => array()), // только для tg-spoiler
		);

		$clean = wp_kses($html, $allowed);

		// Дополнительно удаляем оставшиеся <span> без класса tg-spoiler
		$clean = preg_replace('/<span[^>]*>(.*?)<\/span>/is', '$1', $clean);

		return $clean;
	}
	
    // Вспомогательный метод для обновления сообщения
    private function update_telegram_message_by_product($product_id, $product, $message_id) {
        $product_name = $product->get_name();
        $product_description = $this->sanitize_html_for_telegram($product->get_description());
        $product_price = $this->format_price_for_telegram($product);
        $product_url = get_permalink($product_id);
        $stock_status = $product->get_stock_status();

        $stock_status_text = '';
        switch ($stock_status) {
            case 'instock': $stock_status_text = 'В наличии'; break;
            case 'onbackorder': $stock_status_text = 'Под заказ'; break;
            case 'outofstock': $stock_status_text = 'Нет в наличии'; break;
            default: $stock_status_text = 'Статус неизвестен'; break;
        }

        $message_template = '';
        switch ($stock_status) {
            case 'instock':
                $message_template = get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                break;
            case 'onbackorder':
                $message_template = get_option('tpn_message_template_onbackorder', "🎉 <b>Товар под заказ!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                break;
            case 'outofstock':
                $message_template = get_option('tpn_message_template_outofstock', "🚫 <b>Товар временно отсутствует</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                break;
        }

        $message = str_replace(
            ['{name}', '{description}', '{price}', '{url}', '{stock_status}'],
            [$product_name, $product_description, $product_price, $product_url, $stock_status_text],
            $message_template
        );
		$message = $this->sanitize_html_for_telegram($message);

        $this->telegram_api->edit_telegram_message($message_id, $message, $product_id);
        update_post_meta($product_id, '_tpn_telegram_status', $stock_status);
    }
	
    // Проверка изменения наличия товара
    public function check_stock_status_change($product_id, $stock_status, $product) {
    $message_id = get_post_meta($product_id, '_tpn_telegram_message_id', true);
    $prev_status = get_post_meta($product_id, '_tpn_telegram_status', true);

    // 1. Если стал "нет в наличии" -> удаляем
    if ($stock_status === 'outofstock') {
        if (!empty($message_id)) {
            $this->telegram_api->delete_telegram_message($message_id);
            update_post_meta($product_id, '_tpn_telegram_status', 'deleted');
            delete_post_meta($product_id, '_tpn_telegram_message_id');
            $this->logger->log("Товар ID {$product_id} удалён из Telegram (outofstock).");
        }
        return;
    }

    // 2. Если вернулся в наличие и был удалён -> публикуем как "Снова в наличии"
    if ($stock_status === 'instock' && $prev_status === 'deleted') {
        delete_post_meta($product_id, '_tpn_telegram_status');
        delete_post_meta($product_id, '_tpn_telegram_message_id');

        $message_template = get_option('tpn_message_template_back_in_stock', "🔄 <b>Снова в наличии!</b>...");
        $message = str_replace(['{name}', '{description}', '{price}', '{url}'], [$product->get_name(), $this->sanitize_html_for_telegram($product->get_description()), $this->format_price_for_telegram($product), get_permalink($product_id)], $message_template);
        $message = $this->sanitize_html_for_telegram($message);

        $result = $this->telegram_api->send_telegram_message($message, $this->get_product_image_urls($product), $product_id);
        if (is_wp_error($result)) {
            $this->logger->log("Ошибка отправки 'Снова в наличии' для ID {$product_id}: " . $result->get_error_message());
            // Возвращаем в очередь, если нет фото/таймаут
            if (!in_array($result->get_error_code(), ['missing_bot_token', 'no_image'])) {
                $queue = get_option('tpn_publish_queue', []);
                if (!in_array($product_id, $queue)) $queue[] = $product_id;
                update_option('tpn_publish_queue', $queue);
            }
        } else {
            $this->logger->log("Товар ID {$product_id} снова в наличии — отправлено новое сообщение.");
        }
        return;
    }

    // 3. Обычное обновление (цена/статус)
    if (!empty($message_id)) {
        // Формируем сообщение и вызываем API (он сам решит редактировать или нет, т.к. включено редактирование)
        $product_name = $product->get_name();
        $product_description = $this->sanitize_html_for_telegram($product->get_description());
        $product_price = $this->format_price_for_telegram($product);
        $product_url = get_permalink($product_id);
        $stock_status_text = match($stock_status) { 'instock' => 'В наличии', 'onbackorder' => 'Под заказ', 'outofstock' => 'Нет в наличии', default => 'Статус неизвестен' };
        
        $message_template = match($stock_status) {
            'instock' => get_option('tpn_message_template_instock', "..."),
            'onbackorder' => get_option('tpn_message_template_onbackorder', "..."),
            default => get_option('tpn_message_template_instock', "...")
        };
        $message = str_replace(['{name}', '{description}', '{price}', '{url}', '{stock_status}'], [$product_name, $product_description, $product_price, $product_url, $stock_status_text], $message_template);
        $message = $this->sanitize_html_for_telegram($message);
        
        $this->telegram_api->send_telegram_message($message, $this->get_product_image_urls($product), $product_id);
        update_post_meta($product_id, '_tpn_telegram_status', $stock_status);
        $this->logger->log("Товар ID {$product_id} обновлён. Статус: {$stock_status}.");
    }
}

    // Проверка изменения цены (включая появление/окончание акции)
    public function check_price_change($product_id, $product = null) {
    if (!$product) {
        $product = wc_get_product($product_id);
    }
    if (!$product || !is_object($product)) {
        return;
    }

    // Проверяем, опубликован ли товар
    $message_id = get_post_meta($product_id, '_tpn_telegram_message_id', true);
    if (empty($message_id)) {
        return; // Нечего обновлять
    }

    $current_price = $product->get_price();
    $last_price = get_post_meta($product_id, '_tpn_last_price', true);

    if ($current_price == $last_price) {
        return; // Цена не изменилась
    }

    // === Формируем новое сообщение ===
    $product_name = $product->get_name();
    $product_description = $this->sanitize_html_for_telegram($product->get_description());
    $product_price = $this->format_price_for_telegram($product);
    $product_url = get_permalink($product_id);
    $stock_status = $product->get_stock_status();

    $stock_status_text = match($stock_status) {
        'instock' => 'В наличии',
        'onbackorder' => 'Под заказ',
        'outofstock' => 'Нет в наличии',
        default => 'Статус неизвестен'
    };

    // Выбираем шаблон по статусу
    $message_template = match($stock_status) {
        'instock' => get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>\n<b>Название:</b> {name}\n<b>Описание:</b> {description}\n<b>Цена:</b> {price}\n<b>Складской статус:</b> {stock_status}\n<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>"),
        'onbackorder' => get_option('tpn_message_template_onbackorder', "🎉 <b>Товар под заказ!</b>\n<b>Название:</b> {name}\n<b>Описание:</b> {description}\n<b>Цена:</b> {price}\n<b>Складской статус:</b> {stock_status}\n<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>"),
        'outofstock' => get_option('tpn_message_template_outofstock', "🚫 <b>Товар временно отсутствует</b>\n<b>Название:</b> {name}\n<b>Описание:</b> {description}\n<b>Цена:</b> {price}\n<b>Складской статус:</b> {stock_status}\n<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>"),
        default => get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>\n...")
    };

    $message = str_replace(
        ['{name}', '{description}', '{price}', '{url}', '{stock_status}'],
        [$product_name, $product_description, $product_price, $product_url, $stock_status_text],
        $message_template
    );

    // 🔥 Ключевое: применяем санитизацию ко ВСЕМУ сообщению
    $message = $this->sanitize_html_for_telegram($message);

    // Получаем изображения (для полноты, хотя при редактировании они не отправляются)
    $image_urls = $this->get_product_image_urls($product);

    // Отправляем через send_telegram_message — он сам решит: редактировать или нет
    $this->telegram_api->send_telegram_message($message, $image_urls, $product_id);

    // Обновляем мета
    update_post_meta($product_id, '_tpn_last_price', $current_price);
    update_post_meta($product_id, '_tpn_last_description', $product_description);

    $this->logger->log("Цена товара ID {$product_id} обновлена в Telegram. Новая цена: {$current_price}.");
}

   	public function handle_process_one_from_queue() {
    check_ajax_referer('tpn-process-queue', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Нет прав.');

    $queue = get_option('tpn_publish_queue', []);
    if (empty($queue)) wp_send_json_success(['done' => true, 'message' => 'Очередь пуста.']);

    $post_id = array_shift($queue);
    update_option('tpn_publish_queue', $queue);

    try {
        // Если уже опубликован — пропускаем
        if (!empty(get_post_meta($post_id, '_tpn_telegram_message_id', true))) {
            wp_send_json_success(['done' => false, 'processed' => 0, 'queue_left' => count($queue)]);
        }

        $product = wc_get_product($post_id);
        if (!$product) {
            wp_send_json_success(['done' => false, 'processed' => 0, 'queue_left' => count($queue)]);
        }

        // 🔥 1. Нет в наличии → ставим статус "удален" и очищаем ID сообщения
        if ($product->get_stock_status() === 'outofstock') {
            update_post_meta($post_id, '_tpn_telegram_status', 'deleted');
            delete_post_meta($post_id, '_tpn_telegram_message_id');
            $this->logger->log("Товар ID {$post_id} пропущен (outofstock). Статус → 'удален'.");
            wp_send_json_success(['done' => false, 'processed' => 0, 'queue_left' => count($queue)]);
        }

        $stock = $product->get_stock_status();
        $stock_text = match($stock) { 'instock' => 'В наличии', 'onbackorder' => 'Под заказ', default => 'Статус неизвестен' };
        $tpl = ($stock === 'onbackorder') ? get_option('tpn_message_template_onbackorder', "...") : get_option('tpn_message_template_instock', "...");

        $message = str_replace(
            ['{name}', '{description}', '{price}', '{url}', '{stock_status}'],
            [$product->get_name(), $this->sanitize_html_for_telegram($product->get_description()), $this->format_price_for_telegram($product), get_permalink($post_id), $stock_text],
            $tpl
        );
        $message = $this->sanitize_html_for_telegram($message);

        $result = $this->telegram_api->send_telegram_message($message, $this->get_product_image_urls($product), $post_id);

        // Обработка ошибок API
        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            $msg  = $result->get_error_message();
            $this->logger->log("AJAX ОШИБКА товара {$post_id} [{$code}]: {$msg}");

            if (!in_array($code, ['missing_bot_token', 'missing_admin_id', 'missing_channel_id', 'no_image'])) {
                array_unshift($queue, $post_id);
                update_option('tpn_publish_queue', $queue);
                $resp = ['message' => "Ошибка отправки: {$msg}", 'requeued' => true];
                if ($code === 'telegram_429') {
                    $resp['retry_after'] = $result->get_error_data()['retry_after'] ?? 5;
                }
                wp_send_json_error($resp);
            }
            wp_send_json_error(['message' => "Критическая ошибка: {$msg}"]);
        }

        // Успешная отправка
        update_post_meta($post_id, '_tpn_last_description', $product->get_description());
        update_post_meta($post_id, '_tpn_last_price', $product->get_price());
        
        // 🔥 2. Сбрасываем queued → ставим актуальный статус наличия
        update_post_meta($post_id, '_tpn_telegram_status', $stock);

        $this->logger->log("AJAX: Товар ID {$post_id} успешно отправлен (фото+текст).");
        wp_send_json_success(['done' => false, 'processed' => 1, 'current' => $post_id, 'queue_left' => count($queue)]);
    } catch (Exception $e) {
        $this->logger->log("AJAX ошибка: " . $e->getMessage());
        wp_send_json_error(['message' => $e->getMessage()]);
    }
}
   

    // Добавляем кнопки bulk-действий
    public function add_custom_bulk_action_button() {
    global $post_type;
    if ($post_type !== 'product') return;
    ?>
    <script type="text/javascript">
    jQuery(document).ready(function($) {
        if ($('#tpn-queue-to-telegram').length === 0) {
            $('<button type="button" class="button action" id="tpn-queue-to-telegram">📤 В очередь в ТГ</button>').insertAfter('#doaction');
        }

        $('#tpn-queue-to-telegram').on('click', function(e) {
            e.preventDefault();
            var $btn = $(this);
            var post_ids = [];
            $('input[name="post[]"]:checked').each(function() { post_ids.push($(this).val()); });

            if (post_ids.length === 0) { alert('Выберите хотя бы один товар.'); return; }

            $btn.prop('disabled', true).text('⏳ Добавление...');
            $.ajax({
                url: ajaxurl, type: 'POST',
                data: {
                    action: 'publish_to_telegram',
                    post_ids: post_ids,
                    nonce: '<?php echo wp_create_nonce('tpn-publish-to-telegram'); ?>'
                },
                success: function(res) {
                    if (res.success) {
                        // 🔥 Обновляем статус ТОЛЬКО у реально добавленных товаров
                        (res.data.post_ids || []).forEach(function(id) {
                            $('#post-' + id).find('.column-telegram_published')
                                .html('<span style="color: #dba617;">⏳ В очереди</span>');
                        });
                        $('input[name="post[]"]:checked').prop('checked', false);
                        alert(res.data.post_ids.length > 0 ? '✅ Добавлено: ' + res.data.post_ids.length : 'ℹ️ Выбранные товары уже в очереди или опубликованы.');
                    } else {
                        alert('❌ Ошибка: ' + res.data);
                    }
                },
                error: function() { alert('❌ Ошибка соединения.'); },
                complete: function() { $btn.prop('disabled', false).text('📤 В очередь в ТГ'); }
            });
        });
    });
    </script>
    <?php
}

    // Обработка AJAX для добавления в очередь
    public function handle_ajax_request() {
    check_ajax_referer('tpn-publish-to-telegram', 'nonce');
    if (!current_user_can('manage_options')) wp_send_json_error('Нет прав.');

    $post_ids = isset($_POST['post_ids']) ? array_map('intval', $_POST['post_ids']) : [];
    if (empty($post_ids)) wp_send_json_error('Не выбрано ни одного товара.');

    $queue   = get_option('tpn_publish_queue', []);
    $added   = [];

    foreach ($post_ids as $post_id) {
        $msg_id = get_post_meta($post_id, '_tpn_telegram_message_id', true);
        // Пропускаем, если уже опубликован или уже в очереди
        if (!empty($msg_id) || in_array($post_id, $queue)) {
            continue;
        }
        $queue[] = $post_id;
        update_post_meta($post_id, '_tpn_telegram_status', 'queued');
        $added[] = $post_id;
    }
    update_option('tpn_publish_queue', $queue);
    $this->logger->log("В очередь добавлено: " . count($added) . " товаров.");
    wp_send_json_success(['message' => 'Добавлено в очередь', 'post_ids' => $added]);
}

    // Обработка AJAX для немедленной публикации
    public function handle_publish_now_request() {
        check_ajax_referer('tpn-publish-to-telegram-now', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('У вас нет прав для выполнения этого действия.');
        }
        $post_ids = isset($_POST['post_ids']) ? array_map('intval', $_POST['post_ids']) : array();
        if (empty($post_ids)) {
            wp_send_json_error('Не выбрано ни одного товара.');
        }
        foreach ($post_ids as $post_id) {
            try {
                $message_id = get_post_meta($post_id, '_tpn_telegram_message_id', true);
                if (!empty($message_id)) continue;

                $product = wc_get_product($post_id);
                if (!$product) {
                    $this->logger->log("Ошибка: Товар с ID {$post_id} не найден.");
                    continue;
                }

                $product_name = $product->get_name();
                $product_description = $this->sanitize_html_for_telegram($product->get_description());
                $product_price = $this->format_price_for_telegram($product);
                $product_url = get_permalink($post_id);

                $image_urls = $this->get_product_image_urls($product);

                $stock_status = $product->get_stock_status();
                $stock_status_text = '';
                switch ($stock_status) {
                    case 'instock': $stock_status_text = 'В наличии'; break;
                    case 'onbackorder': $stock_status_text = 'Под заказ'; break;
                    case 'outofstock': $stock_status_text = 'Нет в наличии'; break;
                    default: $stock_status_text = 'Статус неизвестен'; break;
                }

                $message_template = '';
                switch ($stock_status) {
                    case 'instock':
                        $message_template = get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                        break;
                    case 'onbackorder':
                        $message_template = get_option('tpn_message_template_onbackorder', "🎉 <b>Товар под заказ!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                        break;
                    case 'outofstock':
                        $message_template = get_option('tpn_message_template_outofstock', "🚫 <b>Товар временно отсутствует</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                        break;
                }

                $message = str_replace(
                    ['{name}', '{description}', '{price}', '{url}', '{stock_status}'],
                    [$product_name, $product_description, $product_price, $product_url, $stock_status_text],
                    $message_template
                );
				$message = $this->sanitize_html_for_telegram($message);

                $this->telegram_api->send_telegram_message($message, $image_urls, $post_id);

                update_post_meta($post_id, '_tpn_last_description', $product_description);
                update_post_meta($post_id, '_tpn_last_short_description', $product->get_short_description());
                update_post_meta($post_id, '_tpn_last_price', $product_price);
                $this->logger->log("Товар ID {$post_id} успешно опубликован в Telegram (немедленная отправка).");

                sleep(2);
            } catch (Exception $e) {
                $this->logger->log("Ошибка при немедленной публикации товара ID {$post_id}: " . $e->getMessage());
            }
        }
        wp_send_json_success('Товары опубликованы в Telegram.');
    }

    // Метод для cron: НЕ ИСПОЛЬЗУЕТСЯ, но оставлен для совместимости
    public function process_queue_cron() {
        // Можно оставить пустым или удалить
    }

    // Новый метод для обработки всей очереди с паузой 5 секунд
    public function process_queue_all() {
        $queue = get_option('tpn_publish_queue', array());
        if (empty($queue)) return;

        $processed = 0;
        $new_queue = $queue;

        foreach ($queue as $key => $post_id) {
            try {
                $message_id = get_post_meta($post_id, '_tpn_telegram_message_id', true);
                if (!empty($message_id)) {
                    unset($new_queue[$key]);
                    continue;
                }

                $product = wc_get_product($post_id);
                if (!$product) {
                    $this->logger->log("Ошибка: Товар с ID {$post_id} не найден.");
                    unset($new_queue[$key]);
                    continue;
                }

                $product_name = $product->get_name();
                $product_description = $this->sanitize_html_for_telegram($product->get_description());
                $product_price = $this->format_price_for_telegram($product);
                $product_url = get_permalink($post_id);

                $image_urls = $this->get_product_image_urls($product);

                $stock_status = $product->get_stock_status();
                $stock_status_text = '';
                switch ($stock_status) {
                    case 'instock': $stock_status_text = 'В наличии'; break;
                    case 'onbackorder': $stock_status_text = 'Под заказ'; break;
                    case 'outofstock': $stock_status_text = 'Нет в наличии'; break;
                    default: $stock_status_text = 'Статус неизвестен'; break;
                }

                $message_template = '';
                switch ($stock_status) {
                    case 'instock':
                        $message_template = get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                        break;
                    case 'onbackorder':
                        $message_template = get_option('tpn_message_template_onbackorder', "🎉 <b>Товар под заказ!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                        break;
                    case 'outofstock':
                        $message_template = get_option('tpn_message_template_outofstock', "🚫 <b>Товар временно отсутствует</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                        break;
                }

                $message = str_replace(
                    ['{name}', '{description}', '{price}', '{url}', '{stock_status}'],
                    [$product_name, $product_description, $product_price, $product_url, $stock_status_text],
                    $message_template
                );
				$message = $this->sanitize_html_for_telegram($message);

                $this->telegram_api->send_telegram_message($message, $image_urls, $post_id);

                update_post_meta($post_id, '_tpn_last_description', $product_description);
                update_post_meta($post_id, '_tpn_last_short_description', $product->get_short_description());
                update_post_meta($post_id, '_tpn_last_price', $product_price);
                $this->logger->log("Немедленная обработка: Товар ID {$post_id} успешно опубликован в Telegram.");

                unset($new_queue[$key]);
                $processed++;
                sleep(7);
            } catch (Exception $e) {
                $this->logger->log("Немедленная обработка: Ошибка при публикации товара ID {$post_id}: " . $e->getMessage());
                unset($new_queue[$key]);
            }
        }

        update_option('tpn_publish_queue', array_values($new_queue));
        $this->logger->log("Немедленная обработка: Обработано {$processed} товаров из очереди.");
    }

    public function handle_process_queue_now_request() {
        check_ajax_referer('tpn-process-queue-now', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('У вас нет прав для выполнения этого действия.');
        }
        $this->process_queue_all();
        wp_send_json_success('Обработка очереди завершена.');
    }

    

    public function render_queue_page() {
    $queue = get_option('tpn_publish_queue', array());
    echo '<div class="wrap">';
    echo '<h1>Очередь публикации</h1>';
    if (empty($queue)) {
        echo '<p>Очередь пуста.</p>';
    } else {
        echo '<ul style="max-height: 400px; overflow-y: auto; border: 1px solid #ccc; padding: 10px; background: #fff; list-style: none;">';
        foreach ($queue as $post_id) {
            $product = wc_get_product($post_id);
            if ($product) {
                echo '<li style="margin-bottom: 5px;">📦 ID: ' . esc_html($post_id) . ' — ' . esc_html($product->get_name()) . '</li>';
            } else {
                echo '<li style="margin-bottom: 5px; color: #888;">❌ ID: ' . esc_html($post_id) . ' (не найден)</li>';
            }
        }
        echo '</ul>';
    }
    echo '<hr>';
    echo '<button id="clear-queue" class="button button-danger">🗑 Очистить очередь</button>';
    echo '<p class="description">Используйте, если очередь зависла или нужно сбросить её вручную.</p>';
    echo '<hr>';
    echo '<button id="start-queue-processing" class="button button-primary">▶️ Запустить очередь (Авто-повтор)</button>';
    echo '<div id="queue-status" style="margin-top: 10px; padding: 10px; background: #f9f9f9; border-radius: 4px; min-height: 24px;"></div>';
    ?>
    <script type="text/javascript">
    jQuery(document).ready(function ($) {
        let processing = false;
        let errorCount = 0;
        const MAX_ERRORS = 5; // 🔥 Лимит подряд идущих ошибок (защита от бесконечного цикла)

        $('#clear-queue').on('click', function () {
            if (confirm('Очистить очередь?')) {
                $.ajax({
                    url: ajaxurl, type: 'POST',
                    data: { action: 'clear_queue', nonce: '<?php echo wp_create_nonce('tpn-clear-queue'); ?>' },
                    success: function (res) { if (res.success) { alert(res.data); location.reload(); } else { alert('Ошибка: ' + res.data); } }
                });
            }
        });

        $('#start-queue-processing').on('click', function () {
            if (processing) return;
            processing = true;
            errorCount = 0;
            $('#queue-status').html('<span style="color:#2271b1;">⚡ Обработка запущена...</span>');

            function processNext() {
                $.ajax({
                    url: ajaxurl, type: 'POST',
                    data: { action: 'tpn_process_one_from_queue', nonce: '<?php echo wp_create_nonce('tpn-process-queue'); ?>' },
                    success: function (response) {
                        if (response.success) {
                            errorCount = 0; // 🔥 Сброс при успехе
                            if (response.data.done) {
                                $('#queue-status').html('<span style="color:green;">✅ Очередь завершена!</span>');
                                processing = false;
                                setTimeout(function(){ location.reload(); }, 1500);
                            } else {
                                $('#queue-status').text(`✅ Обработан. Осталось: ${response.data.queue_left}`);
                                setTimeout(processNext, 2000);
                            }
                        } else {
                            errorCount++;
                            if (errorCount >= MAX_ERRORS) {
                                $('#queue-status').html(`<span style="color:#d63638;">❌ Ошибок подряд: ${MAX_ERRORS}. Обработка остановлена.</span>`);
                                processing = false;
                                return;
                            }
                            // 🔥 Авто-повтор: используем задержку из API (429) или дефолт 5 сек
                            let wait = response.data.retry_after ? response.data.retry_after * 1000 : 5000;
                            $('#queue-status').html(`<span style="color:#dba617;">⚠️ ${response.data.message}. Повтор через ${wait/1000} сек... (${errorCount})</span>`);
                            setTimeout(processNext, wait);
                        }
                    },
                    error: function () {
                        errorCount++;
                        if (errorCount >= MAX_ERRORS) {
                            $('#queue-status').html('<span style="color:#d63638;">❌ Ошибка сети. Обработка остановлена.</span>');
                            processing = false;
                            return;
                        }
                        $('#queue-status').html('<span style="color:#dba617;">⚠️ Ошибка соединения. Повтор через 5 сек...</span>');
                        setTimeout(processNext, 5000);
                    }
                });
            }
            processNext();
        });
    });
    </script>
    <?php
    echo '</div>';
}

    public function handle_clear_queue_request() {
        check_ajax_referer('tpn-clear-queue', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('У вас нет прав для выполнения этого действия.');
        }
        update_option('tpn_publish_queue', array());
        $this->logger->log("Очередь публикации очищена администратором.");
        wp_send_json_success('Очередь успешно очищена.');
    }

    public function add_telegram_column($columns) {
        $columns['telegram_published'] = 'Опубликован в Telegram';
        return $columns;
    }

    public function show_telegram_column_data($column, $post_id) {
    if ($column === 'telegram_published') {
        $message_id = get_post_meta($post_id, '_tpn_telegram_message_id', true);
        $status     = get_post_meta($post_id, '_tpn_telegram_status', true);

        if (!empty($message_id)) {
            echo '<span style="color: #00a32a;">✔ Опубликован</span>';
        } elseif ($status === 'queued') {
            echo '<span style="color: #dba617;">⏳ В очереди</span>';
        } elseif ($status === 'deleted') {
            echo '<span style="color: #d63638;">🚫 Удален</span>';
        } else {
            echo '<span style="color: #888;">➖ Не опубликован</span>';
        }
    }
}

    public function make_telegram_column_sortable($columns) {
        $columns['telegram_published'] = 'telegram_published';
        return $columns;
    }

    public function handle_telegram_column_sorting($query) {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }
        if ($query->get('orderby') === 'telegram_published') {
            $query->set('meta_key', '_tpn_telegram_message_id');
            $query->set('orderby', 'meta_value');
        }
    }

    public function add_admin_styles() {
        echo '<style>
            .column-telegram_published { width: 150px; }
        </style>';
    }

    public function handle_update_request() {
        check_ajax_referer('tpn-update-telegram-message', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('У вас нет прав для выполнения этого действия.');
        }
        $post_id = isset($_POST['post_id']) ? intval($_POST['post_id']) : 0;
        if (empty($post_id)) {
            wp_send_json_error('Не выбран товар для обновления.');
        }
        try {
            $product = wc_get_product($post_id);
            if (!$product) {
                $this->logger->log("Ошибка: Товар с ID {$post_id} не найден.");
                wp_send_json_error('Товар не найден.');
            }

            $product_name = $product->get_name();
            $product_description = $this->sanitize_html_for_telegram($product->get_description());
            $product_price = $this->format_price_for_telegram($product);
            $product_url = get_permalink($post_id);

            $image_urls = $this->get_product_image_urls($product);

            $stock_status = $product->get_stock_status();
            $stock_status_text = '';
            switch ($stock_status) {
                case 'instock':
                    $stock_status_text = 'В наличии';
                    $message_template = get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                    break;
                case 'onbackorder':
                    $stock_status_text = 'Под заказ';
                    $message_template = get_option('tpn_message_template_onbackorder', "🎉 <b>Товар под заказ!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                    break;
                case 'outofstock':
                    $stock_status_text = 'Нет в наличии';
                    $message_template = get_option('tpn_message_template_outofstock', "🚫 <b>Товар временно отсутствует</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                    break;
                default:
                    $stock_status_text = 'Статус неизвестен';
                    $message_template = get_option('tpn_message_template_instock', "🎉 <b>Новый товар!</b>
<b>Название:</b> {name}
<b>Описание:</b> {description}
<b>Цена:</b> {price}
<b>Складской статус:</b> {stock_status}
<b>Ссылка:</b> <a href='{url}'>Перейти к товару</a>");
                    break;
            }

            $message = str_replace(
                ['{name}', '{description}', '{price}', '{url}', '{stock_status}'],
                [$product_name, $product_description, $product_price, $product_url, $stock_status_text],
                $message_template
            );
			$message = $this->sanitize_html_for_telegram($message);

            $this->telegram_api->send_telegram_message($message, $image_urls, $post_id);

            update_post_meta($post_id, '_tpn_last_updated', current_time('mysql'));
            update_post_meta($post_id, '_tpn_last_description', $product_description);
            update_post_meta($post_id, '_tpn_last_short_description', $product->get_short_description());
            update_post_meta($post_id, '_tpn_last_price', $product_price);
            wp_send_json_success('Сообщение успешно обновлено в Telegram.');
        } catch (Exception $e) {
            wp_send_json_error('Ошибка: ' . $e->getMessage());
        }
    }
	
	public function add_admin_menu() {
    add_menu_page(
        'Telegram Product Notifier',
        'Публикация в ТГ',
        'manage_options',
        'tpn-queue',
        array($this, 'render_queue_page'),
        'dashicons-megaphone',
        100
    );
	}
	
	public function process_queue_cron_fallback() {
    $queue = get_option('tpn_publish_queue', array());
    if (empty($queue)) return;

    $post_id = array_shift($queue);
    update_option('tpn_publish_queue', $queue);

    try {
        if (!empty(get_post_meta($post_id, '_tpn_telegram_message_id', true))) return;
        $product = wc_get_product($post_id);

		if (!$product || $product->get_stock_status() === 'outofstock') {
			if ($product) update_post_meta($post_id, '_tpn_telegram_status', 'deleted');
			delete_post_meta($post_id, '_tpn_telegram_message_id');
			return;
		}

        $stock_text = $product->get_stock_status() === 'onbackorder' ? 'Под заказ' : 'В наличии';
        $tpl = get_option($product->get_stock_status() === 'onbackorder' ? 'tpn_message_template_onbackorder' : 'tpn_message_template_instock', '');
        $message = str_replace(['{name}','{description}','{price}','{url}','{stock_status}'],
            [$product->get_name(), $this->sanitize_html_for_telegram($product->get_description()), $this->format_price_for_telegram($product), get_permalink($post_id), $stock_text], $tpl);
        $message = $this->sanitize_html_for_telegram($message);

        $this->telegram_api->send_telegram_message($message, $this->get_product_image_urls($product), $post_id);
        update_post_meta($post_id, '_tpn_last_price', $product->get_price());
        $this->logger->log("[CRON] Товар ID {$post_id} обработан в фоне.");
    } catch (Exception $e) {
        $this->logger->log("[CRON] Ошибка товара {$post_id}: " . $e->getMessage());
        // Возврат в очередь при ошибке
        array_unshift($queue, $post_id);
        update_option('tpn_publish_queue', $queue);
    						}
	}
}