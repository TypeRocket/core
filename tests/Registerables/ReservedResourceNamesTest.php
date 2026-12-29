<?php
declare(strict_types=1);

namespace Registerables;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypeRocket\Register\PostType;
use TypeRocket\Register\Taxonomy;

class ReservedResourceNamesTest extends TestCase
{
    public static function builtInResources(): array
    {
        return [
            ['wp_font_face', PostType::class],
            ['wp_font_family', PostType::class],
            ['wp_global_styles', PostType::class],
            ['wp_navigation', PostType::class],
            ['wp_template', PostType::class],
            ['wp_template_part', PostType::class],
            ['wp_pattern_category', Taxonomy::class],
            ['wp_template_part_area', Taxonomy::class],
            ['wp_theme', Taxonomy::class],
        ];
    }

    #[DataProvider('builtInResources')]
    public function testCreatingAResourceWithABuiltInNameIsBlocked(string $id, string $class): void
    {
        $lookup = $class === PostType::class ? 'get_post_type_object' : 'get_taxonomy';
        $existing = $lookup($id);
        $noticeHook = isset($GLOBALS['wp_filter']['admin_notices']) ? clone $GLOBALS['wp_filter']['admin_notices'] : null;

        try {
            $resource = new $class('Reserved Name Test');
            $resource->setRawId($id)->register();

            $this->assertTrue($resource->isBlocked());
            $this->assertSame($existing, $lookup($id));
        } finally {
            if ($noticeHook === null) {
                unset($GLOBALS['wp_filter']['admin_notices']);
            } else {
                $GLOBALS['wp_filter']['admin_notices'] = $noticeHook;
            }
        }

        if ($existing) {
            $wrapper = new $class($id);
            $this->assertSame($existing, $wrapper->getExisting());
            $this->assertFalse($wrapper->isBlocked());
        }
    }
}
