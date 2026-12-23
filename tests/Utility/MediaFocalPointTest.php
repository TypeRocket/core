<?php
declare(strict_types=1);

namespace TypeRocket\Tests\Utility;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TypeRocket\Core\Config;
use TypeRocket\Extensions\MediaFocalPoint;

class MediaFocalPointTest extends TestCase
{
    private int $user;
    private int $id;

    protected function setUp(): void
    {
        $this->user = get_current_user_id();
        $admins = get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1]);
        wp_set_current_user((int) $admins[0]);
        $this->id = wp_insert_attachment(['post_title' => 'Focal point', 'post_mime_type' => 'image/jpeg']);
        update_post_meta($this->id, '_wp_attached_file', wp_generate_uuid4() . '.jpg');
        MediaFocalPoint::register();
    }

    protected function tearDown(): void
    {
        $this->unregister();
        wp_delete_attachment($this->id, true);
        wp_set_current_user($this->user);
    }

    private function unregister(): void
    {
        remove_filter('wp_prepare_attachment_for_js', [MediaFocalPoint::class, 'prepare']);
        remove_filter('attachment_fields_to_save', [MediaFocalPoint::class, 'save']);
        remove_action('typerocket_bottom_assets', [MediaFocalPoint::class, 'enqueue']);
    }

    private function save(array $data): void
    {
        $post = get_post($this->id, ARRAY_A);
        $this->assertSame($post, apply_filters('attachment_fields_to_save', $post, $data));
    }

    public function testUntouchedImagesStayUnstoredAndCoordinatesRoundTrip(): void
    {
        $this->assertNull(wp_prepare_attachment_for_js($this->id)['trFocalPoint']);
        $this->assertSame(['x' => 50, 'y' => 50], tr_focal_point($this->id));
        $this->save([]);
        $this->save(['tr_focal_point' => ['x' => '50', 'y' => '50']]);
        $this->assertFalse(metadata_exists('post', $this->id, '_tr_focal_point'));

        $this->save(['tr_focal_point' => ['x' => '0', 'y' => '100']]);
        $this->assertSame(['default' => ['x' => 0, 'y' => 100]], get_post_meta($this->id, '_tr_focal_point', true));
        $this->assertSame(['x' => 0, 'y' => 100], wp_prepare_attachment_for_js($this->id)['trFocalPoint']);
        $this->assertSame('0% 100%', tr_object_position($this->id));
        $this->save(['tr_focal_point' => ['x' => '50', 'y' => '50']]);
        $this->assertFalse(metadata_exists('post', $this->id, '_tr_focal_point'));
        $this->assertSame('50% 50%', tr_object_position($this->id));
    }

    public function testPreservesOtherGroupsAndRejectsInvalidOrIncompleteInput(): void
    {
        $groups = ['mobile' => ['x' => 10, 'y' => 80]];
        update_post_meta($this->id, '_tr_focal_point', $groups);
        $this->assertSame('50% 50%', tr_object_position($this->id));
        $this->save(['tr_focal_point' => ['x' => 12, 'y' => 58, 'mobile' => []]]);
        foreach ([null, -42, 'a', [], false, '-1', '101', '2.7', '9e1'] as $value) {
            $this->save(['tr_focal_point' => ['x' => $value, 'y' => '32']]);
            $this->save(['tr_focal_point' => ['x' => '32', 'y' => $value]]);
        }
        $this->save(['tr_focal_point' => ['x' => 55]]);
        $this->assertSame('12% 58%', tr_object_position($this->id));
        $this->save(['tr_focal_point' => ['x' => 50, 'y' => 50]]);
        $this->assertSame($groups, get_post_meta($this->id, '_tr_focal_point', true));
    }

    public function testSelectableImagesCanSupplyTheDefaultWithoutAnEditNonce(): void
    {
        $this->save(['tr_focal_point' => ['x' => 0, 'y' => 72]]);
        $data = apply_filters('wp_prepare_attachment_for_js', ['type' => 'image', 'nonces' => []], get_post($this->id), []);
        $this->assertSame(['x' => 0, 'y' => 72], $data['trFocalPoint']);
        $this->assertSame([], $data['nonces']);
    }

    public function testOnlyEditableImagesCanBeChanged(): void
    {
        $editor = get_current_user_id();
        wp_set_current_user(0);
        foreach ([0, $editor] as $user) {
            if ($user) {
                wp_set_current_user($user);
                wp_update_post(['ID' => $this->id, 'post_mime_type' => 'application/pdf']);
            }
            $this->assertArrayNotHasKey('trFocalPoint', wp_prepare_attachment_for_js($this->id));
            $this->save(['tr_focal_point' => ['x' => '3', 'y' => '4']]);
            $this->assertFalse(metadata_exists('post', $this->id, '_tr_focal_point'));
        }
    }

    public function testUpgradeWithoutMediaConfigFileKeepsFocalPointsEnabled(): void
    {
        $config = Config::getFromContainer();
        $root = new ReflectionProperty(Config::class, 'root');
        $settings = new ReflectionProperty(Config::class, 'config');
        $originalRoot = $config->getRoot();
        $originalSettings = $settings->getValue($config);
        $directory = sys_get_temp_dir() . '/tr-config-' . wp_generate_uuid4();
        $this->assertTrue(mkdir($directory, 0700));

        try {
            // setUp() already registered the hooks and may have cached media.php.
            $this->unregister();
            $root->setValue($config, $directory);
            $settings->setValue($config, array_diff_key($originalSettings, ['media' => true]));
            $this->assertFileDoesNotExist($config->getRoot() . '/media.php');

            MediaFocalPoint::register();
            $this->assertNotFalse(has_action('typerocket_bottom_assets', [MediaFocalPoint::class, 'enqueue']));
            $this->assertSame('50% 50%', tr_object_position($this->id));
            $this->assertFalse(metadata_exists('post', $this->id, '_tr_focal_point'));

            $this->save(['tr_focal_point' => ['x' => '0', 'y' => '72']]);
            $this->assertSame(['x' => 0, 'y' => 72], wp_prepare_attachment_for_js($this->id)['trFocalPoint']);
            $this->assertSame('0% 72%', tr_object_position($this->id));
        } finally {
            $root->setValue($config, $originalRoot);
            $settings->setValue($config, $originalSettings);
            rmdir($directory);
        }
    }

    public function testMissingConfigEnablesByDefaultAndBothOptOutsDisableEditing(): void
    {
        $config = Config::getFromContainer();
        $property = new ReflectionProperty(Config::class, 'config');
        $original = $property->getValue($config);
        try {
            foreach ([[[], true], [['focal_point' => false], false], [['focal_point' => true], true]] as [$media, $expected]) {
                $this->unregister();
                $property->setValue($config, ['media' => $media] + $original);
                MediaFocalPoint::register();
                $this->assertSame($expected, has_filter('wp_prepare_attachment_for_js', [MediaFocalPoint::class, 'prepare']) !== false);
                $this->assertSame($expected, has_filter('attachment_fields_to_save', [MediaFocalPoint::class, 'save']) !== false);
            }
            $this->unregister();
            add_filter('typerocket_media_focal_point_enabled', '__return_false');
            MediaFocalPoint::register();
            $this->assertFalse(has_action('typerocket_bottom_assets', [MediaFocalPoint::class, 'enqueue']));
            $this->assertArrayNotHasKey('trFocalPoint', wp_prepare_attachment_for_js($this->id));
            $this->save(['tr_focal_point' => ['x' => 0, 'y' => 0]]);
            $this->assertFalse(metadata_exists('post', $this->id, '_tr_focal_point'));
        } finally {
            remove_filter('typerocket_media_focal_point_enabled', '__return_false');
            $property->setValue($config, $original);
        }
    }
}
