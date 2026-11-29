<?php
namespace Vorwerk\Portal\Support;

/**
 * WordPress 6.5+ reads languages/*.l10n.php itself. On older versions this loads the same file
 * into a MO object, so there is still only one translation file to maintain.
 */
final class L10nFallback
{
    public const DOMAIN = 'vorwerk-earning-portal';

    public static function needed(): bool
    {
        return version_compare((string) get_bloginfo('version'), '6.5', '<');
    }

    public static function hooks(): void
    {
        if (!self::needed()) {
            return;
        }
        add_filter('override_load_textdomain', [self::class, 'override'], 10, 3);
        // switch_to_locale() unloads plugin translations; load ours again for the new locale.
        add_action('change_locale', [self::class, 'reload']);
    }

    public static function reload(): void
    {
        unload_textdomain(self::DOMAIN);
        load_plugin_textdomain(self::DOMAIN, false, dirname(plugin_basename(VW_EP_FILE)) . '/languages');
    }

    /**
     * @param bool   $override
     * @param string $domain
     * @param string $mofile
     * @return bool
     */
    public static function override($override, $domain, $mofile)
    {
        if ($domain !== self::DOMAIN || !is_string($mofile) || substr($mofile, -3) !== '.mo') {
            return $override;
        }
        $file = substr($mofile, 0, -3) . '.l10n.php';
        if (!is_readable($file)) {
            return $override;
        }
        $data = include $file;
        if (!is_array($data) || empty($data['messages']) || !is_array($data['messages']) || !class_exists('MO')) {
            return $override;
        }

        $mo = new \MO();
        if (!empty($data['plural-forms'])) {
            $mo->set_header('Plural-Forms', (string) $data['plural-forms']);
        }
        foreach ($data['messages'] as $original => $translation) {
            $context = null;
            if (strpos((string) $original, "\4") !== false) {
                [$context, $original] = explode("\4", (string) $original, 2);
            }
            $parts = explode("\0", (string) $original, 2);
            $mo->add_entry(new \Translation_Entry([
                'singular'     => $parts[0],
                'plural'       => $parts[1] ?? null,
                'is_plural'    => isset($parts[1]),
                'context'      => $context,
                'translations' => explode("\0", (string) $translation),
            ]));
        }

        global $l10n;
        if (isset($l10n[$domain]) && $l10n[$domain] instanceof \MO) {
            $mo->merge_with($l10n[$domain]);
        }
        $l10n[$domain] = $mo;
        return true;
    }
}
