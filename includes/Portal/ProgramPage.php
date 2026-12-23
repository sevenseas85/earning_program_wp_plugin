<?php
namespace Vorwerk\Portal\Portal;

use Vorwerk\Portal\Data\Repository;
use Vorwerk\Portal\Support\Util;

/**
 * "Thể lệ chương trình": one page per program, written in the WordPress block editor by Admin and shown in the
 * portal tab of that name. The type has no public address: only signed-in portal users read it, inside the portal.
 * The first text is generated from the program's dates and active rules and saved as a draft; after that the
 * page belongs to Admin and is never rewritten.
 */
final class ProgramPage
{
    public const TYPE = 'vw_program_page';
    public const META = '_vw_campaign_id';

    private const NOT_PUBLISHED = ['draft', 'pending', 'private', 'future'];

    public static function hooks(): void
    {
        add_action('init', [self::class, 'register'], 4); // before Plugin::maybe_upgrade creates pages
    }

    public static function register(): void
    {
        $manage = array_fill_keys([
            'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts', 'read_private_posts',
        ], 'vw_manage');
        // One page per program, made by the plugin: nobody adds or deletes them by hand.
        $never = array_fill_keys([
            'create_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts',
        ], 'do_not_allow');
        register_post_type(self::TYPE, [
            'labels' => [
                'name' => 'Program pages', 'singular_name' => 'Program page', 'edit_item' => 'Edit program page',
                'search_items' => 'Search program pages', 'not_found' => 'No program pages yet.',
            ],
            'public' => false, 'show_ui' => true, 'show_in_menu' => false, 'show_in_rest' => true,
            'rest_controller_class' => ProgramPageController::class,
            'supports' => ['title', 'editor', 'revisions'], 'rewrite' => false, 'query_var' => false, 'can_export' => false,
            'capability_type' => self::TYPE, 'map_meta_cap' => true, 'capabilities' => $manage + $never,
        ]);
    }

    /** @return array<int, \WP_Post> campaign id => page, whatever its status */
    private static function all(): array
    {
        $out   = [];
        $posts = get_posts([
            'post_type' => self::TYPE, 'post_status' => array_merge(['publish'], self::NOT_PUBLISHED), 'numberposts' => -1,
            'meta_key' => self::META, 'orderby' => 'ID', 'order' => 'ASC',
        ]);
        foreach ($posts as $post) {
            $id       = (int) get_post_meta($post->ID, self::META, true);
            $out[$id] = $out[$id] ?? $post;
        }
        return $out;
    }

    /** Give every program without a page its first draft. Existing pages are never touched. */
    public static function ensure_all(): void
    {
        if (!post_type_exists(self::TYPE)) {
            self::register(); // plugin activation runs after init
        }
        $pages = self::all();
        foreach (Repository::campaigns() as $c) {
            if (isset($pages[$c['id']])) {
                continue;
            }
            wp_insert_post(wp_slash([
                'post_type' => self::TYPE, 'post_status' => 'draft', 'post_title' => $c['campaign_name'],
                'post_content' => self::draft($c, Repository::rules($c['id'])), 'meta_input' => [self::META => $c['id']],
            ]));
        }
    }

    /** Link and state for Campaign & Rules; null when the program has no page. */
    public static function admin_info(int $campaignId): ?array
    {
        $post = self::all()[$campaignId] ?? null;
        return $post ? [
            'url' => admin_url('post.php?post=' . $post->ID . '&action=edit'), 'published' => $post->post_status === 'publish',
        ] : null;
    }

    /** @return array<int, string> campaign id => rendered text of the published pages */
    public static function published(): array
    {
        $out = [];
        foreach (self::all() as $id => $post) {
            if ($post->post_status === 'publish') {
                $out[$id] = self::render($post);
            }
        }
        return $out;
    }

    private static function render(\WP_Post $page): string
    {
        // The portal inside the portal would never end.
        $content = preg_replace('/' . get_shortcode_regex(Shortcode::TAGS) . '/s', '', $page->post_content);
        $before  = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $page;
        setup_postdata($page);
        try {
            return trim((string) apply_filters('the_content', $content));
        } finally {
            $GLOBALS['post'] = $before;
            if ($before instanceof \WP_Post) {
                setup_postdata($before);
            }
        }
    }

    // ------------------------------------------------------------- first draft

    /** Vietnamese starting text in blocks, from the program's settings and active rules. */
    public static function draft(array $c, array $rules): string
    {
        $d    = static fn($date) => Util::human_date((string) $date);
        $time = ['Thời gian chương trình: từ ' . $d($c['start_date']) . ' đến ' . $d($c['end_date']) . '.'];
        if ($c['enroll_open_date'] && $c['enroll_close_date']) {
            $time[] = 'Thời gian đăng ký: từ ' . $d($c['enroll_open_date']) . ' đến ' . $d($c['enroll_close_date']) . '.';
        }
        if ($c['lock_date']) {
            $time[] = 'Ngừng nhận nhập doanh số từ ngày ' . $d($c['lock_date']) . '.';
        }

        $join = [
            'Tư vấn viên được Chủ Studio đăng ký vào chương trình, kèm hợp đồng cộng tác viên.',
            'Mỗi Tư vấn viên đăng ký một lần trong chương trình này.',
        ];
        if ($c['enroll_backdate_days'] !== null) {
            $join[] = 'Chủ Studio chọn ngày đăng ký trong vòng ' . (int) $c['enroll_backdate_days'] . ' ngày gần nhất.';
        }

        $rows = ['advisor' => [], 'studio_owner' => []];
        $tm7  = 0;
        foreach ($rules as $r) {
            if (!(int) $r['is_active']) {
                continue;
            }
            $tm7 += (int) ($r['reward_category'] === 'tm7_device');
            $rows[$r['target_role']][] = [
                $r['rule_label'], (string) $r['reward_item_name'], self::period($r),
                $r['reward_funded_by'] === 'vvn' ? 'Vorwerk Việt Nam' : 'Chủ Studio',
            ];
        }

        $notes = [
            'Chỉ tính TM7 có ngày hóa đơn trong thời hạn của Tư vấn viên.',
            'Mỗi số serial là một máy TM7 và chỉ được ghi nhận một lần trong chương trình này.',
            'Mỗi lần nhập doanh số cần đính kèm hóa đơn.',
        ];
        if (!empty($c['window_cap_at_end'])) {
            $notes[] = 'Thời hạn của Tư vấn viên không vượt quá ngày kết thúc chương trình.';
        }
        if ($tm7 > 1) {
            $notes[] = 'Mỗi Tư vấn viên nhận tối đa 1 TM7 trong chương trình này. Khi đã đạt điều kiện nhận TM7, Tư vấn viên hoàn tất chương trình.';
        }

        $out = [self::heading('Thời gian'), self::items($time), self::heading('Điều kiện tham gia'), self::items($join)];
        foreach (['advisor' => 'Phần thưởng cho Tư vấn viên', 'studio_owner' => 'Phần thưởng cho Chủ Studio'] as $role => $title) {
            if ($rows[$role]) {
                array_push($out, self::heading($title), self::table(['Điều kiện', 'Phần thưởng', 'Thời gian áp dụng', 'Đơn vị trao'], $rows[$role]));
            }
        }
        array_push($out, self::heading('Lưu ý'), self::items($notes));
        return implode("\n\n", $out);
    }

    /** When a rule applies, following RewardEngine::evaluate_advisor() and evaluate_studio(). */
    private static function period(array $r): string
    {
        $from = $r['fixed_window_start'] ? Util::human_date($r['fixed_window_start']) : '';
        $to   = $r['fixed_window_end'] ? Util::human_date($r['fixed_window_end']) : '';
        if ($r['metric_basis'] === 'personal_units' && !$to) {
            $days = $r['window_days'] !== null ? 'Trong ' . (int) $r['window_days'] . ' ngày kể từ ngày đăng ký' : 'Trong thời hạn của Tư vấn viên';
            return $from ? "{$days}, tính doanh số từ {$from}" : $days;
        }
        $what = $r['metric_basis'] === 'enrollment' ? 'Đăng ký ' : '';
        if ($from && $to) {
            $text = "{$what}từ {$from} đến {$to}";
        } elseif ($from) {
            $text = "{$what}từ {$from}";
        } elseif ($to) {
            $text = $what . ($what ? '' : 'từ ngày đăng ký ') . "đến hết {$to}";
        } else {
            $text = 'Trong thời gian chương trình';
        }
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    private static function heading(string $text): string
    {
        return "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">" . esc_html($text) . "</h3>\n<!-- /wp:heading -->";
    }

    /** The list format every supported WordPress version reads (newer editors convert it by themselves). */
    private static function items(array $items): string
    {
        return "<!-- wp:list -->\n<ul><li>" . implode('</li><li>', array_map('esc_html', $items)) . "</li></ul>\n<!-- /wp:list -->";
    }

    private static function table(array $head, array $rows): string
    {
        $row = static fn(array $cells, string $tag) => "<tr><{$tag}>" . implode("</{$tag}><{$tag}>", array_map('esc_html', $cells)) . "</{$tag}></tr>";
        return "<!-- wp:table {\"hasFixedLayout\":false} -->\n<figure class=\"wp-block-table\"><table><thead>" . $row($head, 'th') . '</thead><tbody>'
            . implode('', array_map(static fn($cells) => $row($cells, 'td'), $rows)) . "</tbody></table></figure>\n<!-- /wp:table -->";
    }
}
