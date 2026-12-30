<?php
declare(strict_types=1);

namespace Console;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use TypeRocket\Console\Commands\InspectIcons;
use TypeRocket\Elements\Dashicons;
use TypeRocket\Elements\RegisteredIcons;

class IconInspectionTest extends TestCase
{
    public function testReportIncludesTheDevToolsCatalogAndMarksPostTypeChoices(): void
    {
        $icons = array_column($this->report(), null, 'name');
        $expectedNames = array_merge(Dashicons::new()->iconNames(), array_keys(RegisteredIcons::all()));
        sort($expectedNames, SORT_STRING);

        $this->assertSame($expectedNames, array_keys($icons));

        $expectedMenuNames = array_merge(Dashicons::new()->iconNames(), array_keys(RegisteredIcons::all(true)));
        sort($expectedMenuNames, SORT_STRING);
        $menuIcons = array_filter($icons, static fn (array $icon): bool => $icon['post_type_picker']);
        $this->assertSame($expectedMenuNames, array_keys($menuIcons));
    }

    public function testSearchUsesIndexedTermsAndAcceptsTheExactIconName(): void
    {
        $names = array_column($this->report('LIBRARY reading'), 'name');
        $this->assertContains('dashicons-book', $names);
        $this->assertContains('dashicons-book-alt', $names);
        $this->assertNotContains('dashicons-calendar', $names);
        $this->assertSame(['dashicons-book'], array_column($this->report('dashicons-book'), 'name'));
        $this->assertSame([], $this->report('no-matching-type-rocket-icon-12345'));
    }

    public function testBuiltInKeywordsCoverTheFullCatalogAndSearchAcrossCollections(): void
    {
        $icons = array_column($this->report(), null, 'name');
        $missing = array_filter($icons, static fn (array $icon): bool =>
            preg_match('~^(?:dashicons-|core(?:-admin)?/)~', $icon['name']) && !$icon['keywords']
        );
        $this->assertSame([], array_keys($missing));
        $this->assertContains('ecommerce', $icons['dashicons-cart']['keywords']);
        $this->assertContains('numbered list', $icons['dashicons-editor-ol-rtl']['keywords']);

        $matches = array_column($this->report('ecommerce checkout'), 'name');
        $this->assertContains('dashicons-cart', $matches);
        if (isset($icons['core-admin/cart'], $icons['core/cart'])) {
            $this->assertContains('core-admin/cart', $matches);
            $this->assertContains('core/cart', $matches);
        }
    }

    public function testReportOnlyListsValidDashiconClassNames(): void
    {
        $icons = array_column($this->report(), null, 'name');
        $dashicons = array_filter($icons, static fn (array $icon): bool => $icon['collection'] === 'Dashicons');
        $this->assertArrayHasKey('dashicons-align-full-width', $dashicons);
        $this->assertSame([], preg_grep('~^dashicons-[a-z0-9-]+$~D', array_keys($dashicons), PREG_GREP_INVERT));
    }

    public function testSearchUsesRegisteredSvgKeywordsAndCollectionLabels(): void
    {
        if (!function_exists('wp_is_valid_icon_name')) {
            $this->markTestSkipped('Registered icon keywords require WordPress 7.2.');
        }

        $collection = 'tr-cli-icon-test';
        $name = $collection . '/marker';
        $this->assertTrue(wp_register_icon_collection($collection, ['label' => 'Example Documents', 'public' => false]));

        try {
            $this->assertTrue(wp_register_icon($name, [
                'label' => 'Marker',
                'content' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/></svg>',
                'keywords' => ['manuscript shelf'],
            ]));

            $this->assertSame([[
                'name' => $name,
                'label' => 'Marker',
                'collection' => 'Example Documents',
                'post_type_picker' => true,
                'keywords' => ['manuscript shelf'],
            ]], $this->report('example MANUSCRIPT shelf'));
        } finally {
            wp_unregister_icon_collection($collection);
        }
    }

    /**
     * Read the report through the command's shared Galaxy and WP-CLI entry point.
     * @param string|null $search An icon name or search terms.
     * @return array
     */
    private function report(?string $search = null): array
    {
        $output = new BufferedOutput();
        (new InspectIcons())->write($output, 'json', $search);

        return json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
    }
}
