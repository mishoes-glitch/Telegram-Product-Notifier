<?php
defined('ABSPATH') || exit;

class TPN_GitHub_Updater {

    private $file = 'telegram-product-notifier/telegram-product-notifier.php';
    private $slug = 'telegram-product-notifier';
    private $repo = 'mishoes-glitch/Telegram-Product-Notifier';
    private $key  = 'tpn_gh_release';
    private $version;

    public function __construct($main_file) {
        $this->version = get_file_data($main_file, ['Version' => 'Version'])['Version'];
        add_filter('pre_set_site_transient_update_plugins', [$this, 'check']);
        add_filter('plugins_api', [$this, 'info'], 20, 3);
        add_filter('upgrader_source_selection', [$this, 'fix_dir'], 10, 4);
        add_action('upgrader_process_complete', function () {
            delete_transient($this->key);
            delete_site_transient('update_plugins');
        });
    }

    private function release() {
        if (isset($_GET['force-check'])) delete_transient($this->key);
        if (false !== ($c = get_transient($this->key))) return $c === 'err' ? false : $c;
        $r = wp_remote_get("https://api.github.com/repos/{$this->repo}/releases/latest", [
            'timeout' => 15,
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'WordPress; ' . home_url()],
        ]);
        $rel = (!is_wp_error($r) && 200 === wp_remote_retrieve_response_code($r))
            ? json_decode(wp_remote_retrieve_body($r)) : null;
        if (empty($rel->tag_name)) { set_transient($this->key, 'err', 15 * MINUTE_IN_SECONDS); return false; }
        set_transient($this->key, $rel, 6 * HOUR_IN_SECONDS);
        return $rel;
    }

    private function zip($rel) {
        foreach ((array) ($rel->assets ?? []) as $a) {
            if (preg_match('/\.zip$/i', $a->name)) return $a->browser_download_url;
        }
        return '';
    }

    public function check($t) {
        if (empty($t->checked) || !($rel = $this->release())) return $t;
        $new = ltrim($rel->tag_name, 'vV');
        $zip = $this->zip($rel);
        $i = (object) [
            'slug' => $this->slug, 'plugin' => $this->file, 'new_version' => $new,
            'url' => "https://github.com/{$this->repo}", 'package' => $zip,
            'icons' => [], 'banners' => [], 'requires_php' => '7.4',
        ];
        if ($zip && version_compare($this->version, $new, '<')) {
            $t->response[$this->file] = $i;
        } else {
            $i->new_version = $this->version; $i->package = '';
            $t->no_update[$this->file] = $i;
        }
        return $t;
    }

    public function info($res, $action, $args) {
        if ('plugin_information' !== $action || ($args->slug ?? '') !== $this->slug || !($rel = $this->release())) return $res;
        return (object) [
            'name' => 'Telegram Product Notifier', 'slug' => $this->slug,
            'version' => ltrim($rel->tag_name, 'vV'), 'author' => 'mishoes-glitch',
            'homepage' => "https://github.com/{$this->repo}",
            'download_link' => $this->zip($rel),
            'sections' => [
                'description' => 'Уведомления о товарах в Telegram.',
                'changelog' => wpautop(esc_html($rel->body ?? '')),
            ],
        ];
    }

    public function fix_dir($source, $remote, $upgrader, $extra = []) {
        global $wp_filesystem;
        if (($extra['plugin'] ?? '') !== $this->file) return $source;
        $want = trailingslashit($remote) . $this->slug;
        if (untrailingslashit($source) === untrailingslashit($want)) return $source;
        return $wp_filesystem->move($source, $want, true) ? trailingslashit($want) : $source;
    }
}
