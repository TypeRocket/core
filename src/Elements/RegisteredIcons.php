<?php
namespace TypeRocket\Elements;

use WP_Icon_Collections_Registry;
use WP_Icons_Registry;

class RegisteredIcons
{
    /**
     * List registered SVGs and their collection labels for an icon browser.
     *
     * @param bool $forMenus Limit the list to icons intended for admin menus.
     * @return array<string, array{name: string, label: string, collection: string, source: string, preview: string}>
     */
    public static function all(bool $forMenus = false): array
    {
        if (!function_exists('wp_get_icon') || ($forMenus && !function_exists('wp_is_valid_icon_name'))) {
            return [];
        }

        $collections = WP_Icon_Collections_Registry::get_instance()->get_all_registered();
        $sources = array_column($collections, 'label', 'slug');
        $icons = [];

        foreach (WP_Icons_Registry::get_instance()->get_registered_icons() as $icon) {
            $name = $icon['name'];
            $collection = $icon['collection'];

            if (($forMenus && !static::isMenuIcon($name)) || empty($icon['content'])) {
                continue;
            }

            $preview = wp_get_icon($name, ['size' => 20]);
            if ($preview === '') {
                continue;
            }

            $icons[$name] = [
                'name' => $name,
                'label' => $icon['label'],
                'collection' => $collection,
                'source' => $sources[$collection] ?? $collection,
                'preview' => $preview,
            ];
        }

        return $icons;
    }

    /**
     * Check whether WordPress supports the name in an admin menu.
     *
     * The registry may be populated later in the request.
     *
     * @param string $name Namespaced collection and icon name.
     * @return bool
     */
    public static function isMenuIcon(string $name): bool
    {
        return function_exists('wp_is_valid_icon_name')
            && wp_is_valid_icon_name($name)
            && !str_starts_with($name, 'core/');
    }
}
