<?php
namespace Vorwerk\Portal\Support;

/**
 * Updates the plugin from GitHub Releases. Each release must carry an asset named
 * vorwerk-earning-portal.zip whose top folder is vorwerk-earning-portal/ (built by .github/workflows/release.yml).
 *
 * wp-config.php overrides: VW_EP_GITHUB_REPO ("owner/name"), VW_EP_GITHUB_TOKEN (private repositories).
 */
final class GithubUpdater
{
    public const REPO      = 'sevenseas85/earning_program_wp_plugin';
    public const ASSET     = 'vorwerk-earning-portal.zip';
    private const CACHE    = 'vw_ep_github_release';
    private const TTL      = 6 * HOUR_IN_SECONDS;
    private const FAIL_TTL = HOUR_IN_SECONDS;

    public static function hooks(): void
    {
        add_filter('pre_set_site_transient_update_plugins', [self::class, 'inject']);
        add_filter('plugins_api', [self::class, 'details'], 20, 3);
        add_filter('upgrader_source_selection', [self::class, 'fix_folder'], 10, 4);
        add_filter('http_request_args', [self::class, 'auth'], 10, 2);
        add_filter('upgrader_pre_download', [self::class, 'pre_download'], 10, 2);
        add_filter('plugin_action_links_' . self::basename(), [self::class, 'action_links']);
        add_action('admin_post_vw_ep_check_update', [self::class, 'check_now']);
        add_action('upgrader_process_complete', [self::class, 'flush'], 10, 0);
    }

    public static function repo(): string
    {
        return defined('VW_EP_GITHUB_REPO') && VW_EP_GITHUB_REPO ? (string) VW_EP_GITHUB_REPO : self::REPO;
    }

    private static function token(): string
    {
        return defined('VW_EP_GITHUB_TOKEN') ? (string) VW_EP_GITHUB_TOKEN : '';
    }

    private static function basename(): string
    {
        return plugin_basename(VW_EP_FILE);
    }

    private static function slug(): string
    {
        return dirname(self::basename());
    }

    public static function flush(): void
    {
        delete_site_transient(self::CACHE);
    }

    /** Latest release as [version, package, notes, url, published], or null when unknown. */
    public static function release(bool $force = false): ?array
    {
        $cached = $force ? false : get_site_transient(self::CACHE);
        if (is_array($cached)) {
            return $cached['version'] ? $cached : null;
        }

        $response = wp_remote_get('https://api.github.com/repos/' . self::repo() . '/releases/latest', [
            'timeout' => 10,
            'headers' => ['Accept' => 'application/vnd.github+json'],
        ]);
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = is_wp_error($response) ? null : json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($body) || empty($body['tag_name'])) {
            set_site_transient(self::CACHE, ['version' => ''], self::FAIL_TTL);
            return null;
        }

        $package = '';
        foreach ((array) ($body['assets'] ?? []) as $asset) {
            if (($asset['name'] ?? '') === self::ASSET) {
                // With a token, download through the API (works for private repositories).
                $package = self::token() !== '' ? (string) $asset['url'] : (string) $asset['browser_download_url'];
                break;
            }
        }
        if ($package === '') {
            $package = (string) ($body['zipball_url'] ?? '');
        }

        $notes   = (string) ($body['body'] ?? '');
        $release = [
            'version'      => ltrim((string) $body['tag_name'], 'vV'),
            'package'      => $package,
            'notes'        => $notes,
            'url'          => (string) ($body['html_url'] ?? 'https://github.com/' . self::repo()),
            'published'    => (string) ($body['published_at'] ?? ''),
            'requires'     => self::meta($notes, 'Requires at least', '5.8'),
            'requires_php' => self::meta($notes, 'Requires PHP', '7.4'),
            'tested'       => self::meta($notes, 'Tested up to', ''),
        ];
        set_site_transient(self::CACHE, $release, self::TTL);
        return $release;
    }

    /** Reads "Requires PHP: 7.4"-style lines from the release notes. */
    private static function meta(string $notes, string $key, string $default): string
    {
        return preg_match('/^\W*' . preg_quote($key, '/') . '\W*:\s*([0-9.]+)/mi', $notes, $m) ? $m[1] : $default;
    }

    /**
     * @param mixed $transient
     * @return mixed
     */
    public static function inject($transient)
    {
        if (!is_object($transient)) {
            return $transient;
        }
        $release = self::release() ?: [
            'version' => VW_EP_VERSION, 'package' => '', 'requires' => '5.8', 'requires_php' => '7.4', 'tested' => '',
        ];
        $item = (object) [
            'id'           => 'github.com/' . self::repo(),
            'slug'         => self::slug(),
            'plugin'       => self::basename(),
            'new_version'  => $release['version'],
            'url'          => 'https://github.com/' . self::repo(),
            'package'      => $release['package'],
            'requires'     => $release['requires'],
            'requires_php' => $release['requires_php'],
            'tested'       => $release['tested'],
            'icons'        => [],
            'banners'      => [],
        ];
        if (version_compare($release['version'], VW_EP_VERSION, '>') && $release['package'] !== '') {
            $transient->response[self::basename()] = $item;
            unset($transient->no_update[self::basename()]);
        } else {
            $item->new_version = VW_EP_VERSION;
            $item->package     = '';
            $transient->no_update[self::basename()] = $item;
            unset($transient->response[self::basename()]);
        }
        return $transient;
    }

    /**
     * "View details" pop-up.
     *
     * @param mixed  $result
     * @param string $action
     * @param object $args
     * @return mixed
     */
    public static function details($result, $action, $args)
    {
        if ($action !== 'plugin_information' || !isset($args->slug) || $args->slug !== self::slug()) {
            return $result;
        }
        $release = self::release();
        $data    = get_file_data(VW_EP_FILE, ['Name' => 'Plugin Name', 'Description' => 'Description', 'Author' => 'Author']);
        return (object) [
            'name'          => $data['Name'],
            'slug'          => self::slug(),
            'version'       => $release['version'] ?? VW_EP_VERSION,
            'author'        => $data['Author'],
            'homepage'      => 'https://github.com/' . self::repo(),
            'requires'      => $release['requires'] ?? '5.8',
            'requires_php'  => $release['requires_php'] ?? '7.4',
            'tested'        => $release['tested'] ?? '',
            'last_updated'  => $release['published'] ?? '',
            'download_link' => $release['package'] ?? '',
            'sections'      => [
                'description' => esc_html($data['Description']),
                'changelog'   => $release ? self::markdown($release['notes']) : 'No release information available.',
            ],
        ];
    }

    /** Minimal Markdown (headings, bullets, bold, code, links) to HTML for release notes. */
    private static function markdown(string $md): string
    {
        $html = [];
        $list = false;
        foreach (preg_split('/\r?\n/', esc_html($md)) as $line) {
            $line = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line);
            $line = preg_replace('/`([^`]+)`/', '<code>$1</code>', $line);
            $line = preg_replace('/\[([^\]]+)\]\((https?:[^)\s]+)\)/', '<a href="$2">$1</a>', $line);
            if (preg_match('/^\s*[-*]\s+(.*)$/', $line, $m)) {
                if (!$list) {
                    $html[] = '<ul>';
                    $list   = true;
                }
                $html[] = '<li>' . $m[1] . '</li>';
                continue;
            }
            if ($list) {
                $html[] = '</ul>';
                $list   = false;
            }
            if (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
                $html[] = '<h4>' . $m[2] . '</h4>';
            } elseif (trim($line) !== '') {
                $html[] = '<p>' . $line . '</p>';
            }
        }
        if ($list) {
            $html[] = '</ul>';
        }
        return implode("\n", $html);
    }

    /**
     * GitHub's auto-generated zipballs unpack to "owner-repo-hash/"; rename to the plugin folder.
     *
     * @param mixed $source
     * @param mixed $remote
     * @param mixed $upgrader
     * @param array $extra
     * @return mixed
     */
    public static function fix_folder($source, $remote, $upgrader, $extra = [])
    {
        global $wp_filesystem;
        if (is_wp_error($source) || ($extra['plugin'] ?? '') !== self::basename() || !$wp_filesystem) {
            return $source;
        }
        $want = trailingslashit($remote) . self::slug() . '/';
        if (untrailingslashit($source) === untrailingslashit($want)) {
            return $source;
        }
        return $wp_filesystem->move($source, $want, true) ? $want : $source;
    }

    /**
     * Token for api.github.com (release lookups and private asset downloads).
     *
     * @param array  $args
     * @param string $url
     * @return array
     */
    public static function auth($args, $url)
    {
        $token = self::token();
        if ($token === '' || strpos((string) $url, 'https://api.github.com/repos/' . self::repo() . '/') !== 0) {
            return $args;
        }
        $args['headers'] = (array) ($args['headers'] ?? []);
        $args['headers']['Authorization'] = 'Bearer ' . $token;
        if (strpos($url, '/releases/assets/') !== false) {
            $args['headers']['Accept'] = 'application/octet-stream';
        }
        return $args;
    }

    /**
     * Private assets: GitHub answers the API download with a redirect to signed storage, which must be
     * fetched without the token. Resolve the redirect here and download the signed URL directly.
     *
     * @param mixed  $reply
     * @param string $package
     * @return mixed
     */
    public static function pre_download($reply, $package)
    {
        if ($reply !== false || self::token() === ''
            || strpos((string) $package, 'https://api.github.com/repos/' . self::repo() . '/releases/assets/') !== 0) {
            return $reply;
        }
        $response = wp_remote_get($package, ['redirection' => 0, 'timeout' => 30]);
        $location = is_wp_error($response) ? '' : (string) wp_remote_retrieve_header($response, 'location');
        if ($location === '') {
            return new \WP_Error('vw_ep_download', 'Could not download the release from GitHub. Check VW_EP_GITHUB_TOKEN.');
        }
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        return download_url($location, 300);
    }

    /** @param array $links */
    public static function action_links($links): array
    {
        if (current_user_can('update_plugins')) {
            $url     = wp_nonce_url(admin_url('admin-post.php?action=vw_ep_check_update'), 'vw_ep_check_update');
            $links[] = '<a href="' . esc_url($url) . '">Check for updates now</a>';
        }
        return (array) $links;
    }

    public static function check_now(): void
    {
        if (!current_user_can('update_plugins')) {
            wp_die('You do not have permission to update plugins.');
        }
        check_admin_referer('vw_ep_check_update');
        self::flush();
        self::release(true);
        delete_site_transient('update_plugins');
        wp_update_plugins();
        wp_safe_redirect(admin_url('plugins.php'));
        exit;
    }
}
