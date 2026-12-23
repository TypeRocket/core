<?php
declare(strict_types=1);

namespace TypeRocket\tests\Fields;

use PHPUnit\Framework\TestCase;
use TypeRocket\Elements\BaseForm;

class FieldControlsTest extends TestCase
{
    public function testTooltipsRenderFreshTargetsForSavedRowsAndTemplates(): void
    {
        $form = (new BaseForm())->setModel(['cards' => [170000000001 => ['heading' => 'A'], 170000000009 => ['heading' => 'B']]]);
        $heading = $form->text('Heading')->setHelp('Always visible');
        $this->assertStringNotContainsString('tr-field-tooltip', $heading->getFormString());
        $heading->setTooltip('Keep it <short>');
        $html = $form->repeater('Cards')->setFields([$heading])->getString();
        $this->assertSame(3, substr_count($html, 'Always visible'));
        $this->assertSame(3, substr_count($html, 'Keep it &lt;short&gt;'));

        if (function_exists('wp_get_toggletip')) {
            $this->assertSame(3, substr_count($html, '</label><span class="wp-tooltip'));
            $this->assertStringContainsString('aria-label="Help for Heading"', $html);
            preg_match_all('/popovertarget="([^"]+)"/', $html, $targets);
            $this->assertCount(3, array_unique($targets[1]));
            foreach (array_count_values($targets[1]) as $id => $count) {
                $this->assertSame(2, $count);
                $this->assertSame(1, substr_count($html, 'id="' . $id . '"'));
            }
        }

        $hidden = $heading->setLabelOption(false)->getFormString();
        $this->assertStringNotContainsString('tr-field-tooltip', $hidden);
        $this->assertStringContainsString('Always visible Keep it &lt;short&gt;', $hidden);
    }

    public function testRepeaterRowNumbersAreOptionalAndPreserveKeys(): void
    {
        $form = (new BaseForm())->setModel(['cards' => [170000000009 => ['name' => 'Sample']]]);
        $cards = $form->repeater('Cards')->setFields([$form->text('Name')]);
        $original = $cards->getString();
        $this->assertStringNotContainsString('tr-repeater-numbered', $original);
        $this->assertStringNotContainsString('<h2>', $original);

        $numbered = $cards->showRowNumbers()->setSetting('contracted', true)->getString();
        $this->assertStringContainsString('tr-repeater-numbered tr-repeater-collapse', $numbered);
        $this->assertSame(2, substr_count($numbered, '<h2>Row</h2>'));
        $this->assertStringContainsString('name="tr[cards][170000000009][name]"', $numbered);
        $this->assertSame(2, substr_count($cards->setTitle('Card')->getString(), '<h2>Card</h2>'));
        $this->assertStringNotContainsString('tr-repeater-numbered', $cards->showRowNumbers(false)->getString());
    }

    public function testFileIconsUseAttachmentExtensionsAndIgnoreQueryStrings(): void
    {
        $id = wp_insert_attachment(['post_title' => 'File icons', 'post_mime_type' => 'application/octet-stream']);
        $file = (new BaseForm())->setModel(['asset' => $id])->file('Asset');
        $url = 'https://example.org/file';
        $replace = static function ($source, $attachment) use (&$url, $id) {
            return $attachment === $id ? $url : $source;
        };
        add_filter('wp_get_attachment_url', $replace, 10, 2);
        try {
            foreach ([
                'ZIP' => 'media-archive', 'jpg' => 'format-image', 'webm' => 'media-video',
                'mp4' => 'media-video', 'wav' => 'media-audio', 'pdf' => 'pdf',
                'docx' => 'media-document', 'csv' => 'media-spreadsheet', 'unknown' => 'media-default',
            ] as $extension => $icon) {
                $url = 'https://example.org/asset.' . $extension . '?name=other.png';
                $this->assertStringContainsString('class="dashicons dashicons-' . $icon . '"', $file->getString());
            }
        } finally {
            remove_filter('wp_get_attachment_url', $replace, 10);
            wp_delete_attachment($id, true);
        }
    }

    public function testImageModesPreserveLegacyIdsAndOnlyAddAnOptInSibling(): void
    {
        $preview = static fn($src, $id) => $id ? ["https://example.org/$id.png", 150, 150, false] : false;
        add_filter('wp_get_attachment_image_src', $preview, 10, 2);
        try {
            $form = (new BaseForm())->setModel(['group' => ['photo' => 41, 'alternate' => 42]]);
            $field = $form->image('group.photo');
            $original = $field->getString();
            $this->assertSame(1, substr_count($original, '<input '));
            $this->assertStringContainsString('name="tr[group][photo]" value="41"', $original);
            $this->assertStringNotContainsString('tr-image-modes', $original);
            $html = $field->colorModes()->getString();
            $this->assertSame(2, substr_count($html, '<input '));
            $this->assertStringContainsString('name="tr[group][photo]" value="41"', $html);
            $this->assertStringContainsString('name="tr[group][photo_dark]" value="41"', $html);
            $this->assertStringContainsString('name="tr[group][alternate]" value="42"',
                $field->colorModes(darkName: 'alternate')->getString());
            $this->assertStringNotContainsString('[alternate]', $field->colorModes(false)->getString());

            $form->setModel(['cards' => [170000000012 => ['cover' => 41, 'cover_dark' => 42]]]);
            $html = $form->repeater('Cards')->setFields([$form->image('Cover')->colorModes()])->getString();
            $this->assertStringContainsString('name="tr[cards][170000000012][cover]" value="41"', $html);
            $this->assertStringContainsString('name="tr[cards][170000000012][cover_dark]" value="42"', $html);

            $form->setModel(['photo' => ['id' => 41], 'photo_dark' => '0']);
            $html = $form->image('Photo')->colorModes()->getString();
            $this->assertStringContainsString('name="tr[photo]" value="41"', $html);
            $this->assertStringContainsString('name="tr[photo_dark]" value="0"', $html);
        } finally {
            remove_filter('wp_get_attachment_image_src', $preview, 10);
        }
    }

    public function testAlphaColorsAreOptIn(): void
    {
        $form = (new BaseForm())->setModel(['overlay' => '#3858e900', 'accent' => '#abc', 'bad' => '#12345xyz']);
        $color = $form->color('Overlay')->allowAlpha();
        $html = $color->getString();
        $this->assertStringContainsString('class="tr-color-alpha"', $html);
        $this->assertStringContainsString('value="#3858e900"', $html);
        $this->assertStringContainsString('name="tr[overlay]"', $html);
        $this->assertStringContainsString('value="#abc"', $form->color('Accent')->allowAlpha()->getString());
        $this->assertStringContainsString('value="#000000"', $form->color('Bad')->allowAlpha()->getString());
        $this->assertStringContainsString('value="#3858e980"', $form->color('Other')->allowAlpha()->setDefault('#3858e980')->getString());
        $this->assertStringNotContainsString('tr-color-alpha', $color->allowAlpha(false)->getString());
        $this->assertStringContainsString('value="#000000"', $form->color('Overlay')->getString());
    }

    public function testOtherAndClearedValuesRoundTrip(): void
    {
        $form = (new BaseForm())->setModel(['industry' => 'Research & Design', 'launch' => '']);
        $html = $form->radio('Industry')->setOptions(['Retail' => 'retail'])->allowOther()->getString();
        $this->assertSame(2, substr_count($html, 'name="tr[industry]"'));
        $this->assertStringContainsString('value="Research &amp; Design"', $html);
        $this->assertSame(1, substr_count($html, 'checked="checked"'));
        $date = $form->date('Launch')->setDefault('2026-01-01')->clearable()->getString();
        $this->assertStringNotContainsString('2026-01-01', $date);
        $this->assertStringContainsString('tr-date-clear', $date);
        $this->assertStringNotContainsString('tr-password-toggle', $form->password('Secret')->getString());
        $this->assertStringNotContainsString('tr-textarea-auto', $form->textarea('Notes')->getString());
    }
}
