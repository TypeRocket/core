<?php
namespace TypeRocket\Extensions;

use TypeRocket\Core\Config;
use WP_Post;

class MediaFocalPoint
{
    public const META_KEY = '_tr_focal_point';
    private const CENTER = ['x' => 50, 'y' => 50];

    public static function register(): void
    {
        if (!apply_filters('typerocket_media_focal_point_enabled', Config::get('media.focal_point', true))) {
            return;
        }

        add_filter('wp_prepare_attachment_for_js', [static::class, 'prepare'], 10, 2);
        add_filter('attachment_fields_to_save', [static::class, 'save'], 10, 2);
        add_action('typerocket_bottom_assets', [static::class, 'enqueue'], 10, 2);
    }

    /** @return array{x: int, y: int} */
    public static function get(int $attachmentId): array
    {
        $groups = get_post_meta($attachmentId, self::META_KEY, true);
        $point = is_array($groups) ? $groups['default'] ?? null : null;
        return self::coordinates($point) ?? self::CENTER;
    }

    private static function coordinates(mixed $point): ?array
    {
        if (!is_array($point)) {
            return null;
        }

        $result = [];
        foreach (['x', 'y'] as $axis) {
            $value = $point[$axis] ?? null;
            if ((!is_int($value) && !is_string($value)) || !preg_match('/^(?:100|[0-9]{1,2})$/D', (string) $value)) {
                return null;
            }
            $result[$axis] = (int) $value;
        }

        return $result;
    }

    public static function prepare(array $data, WP_Post $post): array
    {
        // Authors can select library images they cannot edit. The update nonce
        // still gates the editor, and save() checks the attachment capability.
        if (($data['type'] ?? '') === 'image' && (!empty($data['nonces']['update']) || current_user_can('upload_files'))) {
            $point = static::get($post->ID);
            // A null resets Backbone's cached value when the editor returns to center.
            $data['trFocalPoint'] = $point === self::CENTER ? null : $point;
        }

        return $data;
    }

    public static function enqueue(string $url, array $manifest): void
    {
        $file = $manifest['/js/media-focal-point.js'] ?? null;
        $post = get_post();
        $edit = get_current_screen()?->base === 'post' && $post?->post_type === 'attachment'
            && wp_attachment_is_image($post) && current_user_can('edit_post', $post->ID);
        if (!$file || (!$edit && !did_action('wp_enqueue_media'))) {
            return;
        }

        $handle = 'typerocket-media-focal-point';
        $deps = ['wp-i18n'];
        if (did_action('wp_enqueue_media')) {
            $deps[] = 'media-views';
        }
        wp_enqueue_script($handle, $url . $file, $deps, false, true);
        wp_set_script_translations($handle, 'typerocket-domain');

        // The standalone Edit Media screen doesn't necessarily load wp.media.
        if ($edit) {
            wp_add_inline_script($handle, 'window.trMediaAttachment = ' . wp_json_encode([
                'id' => $post->ID,
                'url' => wp_get_attachment_url($post->ID),
                'point' => static::get($post->ID),
            ], JSON_HEX_TAG) . ';', 'before');
        }
    }

    public static function save(array $post, $attachment): array
    {
        // WordPress checks the attachment nonce in both the AJAX and Edit Media handlers.
        $id = (int) ($post['ID'] ?? 0);
        $point = self::coordinates($attachment['tr_focal_point'] ?? null);
        if (!$point || !$id || get_post_type($id) !== 'attachment' || !wp_attachment_is_image($id) || !current_user_can('edit_post', $id)) {
            return $post;
        }

        // The compatibility form submits every field, even when another plugin saved a change.
        $stored = get_post_meta($id, self::META_KEY, true);
        $groups = is_array($stored) ? $stored : [];
        if ($point === (self::coordinates($groups['default'] ?? null) ?? self::CENTER)) {
            return $post;
        }

        if ($point === self::CENTER) {
            unset($groups['default']);
        } else {
            $groups['default'] = $point;
        }

        if ($groups) {
            update_post_meta($id, self::META_KEY, $groups);
        } else {
            delete_post_meta($id, self::META_KEY);
        }

        return $post;
    }
}
