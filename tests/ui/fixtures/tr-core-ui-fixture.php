<?php
/**
 * TypeRocket Core UI test fixture (must-use plugin).
 *
 * Copy to wordpress/wp-content/mu-plugins/ in a local test install. It is for
 * UI tests only: do not commit the copy and do not use it on a real site.
 *
 * It adds an admin page with Core fields holding fixed values for the UI
 * tests to look at.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('typerocket_loaded', function () {
    // A stand-in model, so the fields always show the same saved values.
    if (!class_exists('TrCoreUiFixtureModel')) {
        class TrCoreUiFixtureModel implements \TypeRocket\Interfaces\Formable
        {
            public function getFieldValue($field)
            {
                $name = $field instanceof \TypeRocket\Elements\Fields\Field ? $field->getName() : (string) $field;

                $values = [
                    'fixture_text' => 'Fixture text',
                    'fixture_toggle' => '1',
                    'fixture_select' => 'b',
                    'fixture_chosen' => 'b',
                    'fixture_chosen_multiple' => ['a', 'c'],
                    'fixture_items' => ['First item', 'Second item'],
                    'fixture_repeater' => [
                        1 => ['row_title' => 'Row one'],
                        2 => ['row_title' => 'Row two'],
                    ],
                    'tab_one_text' => 'Tab one text',
                    'tab_two_text' => 'Tab two text',
                    'top_one_text' => 'Top one text',
                    'top_two_text' => 'Top two text',
                    'button_fixture_items' => ['First item', 'Second item'],
                    'compact_picker_chosen' => 'a',
                    'compact_picker_multiple' => ['a', 'c'],
                    'button_fixture_repeater' => [
                        1 => ['button_row_label' => 'First row'],
                        2 => ['button_row_label' => 'Second row'],
                    ],
                    'button_fixture_matrix' => [1 => ['tr_ui_button_panel' => ['button_row_label' => 'Matrix panel']]],
                    'button_fixture_builder' => [1 => ['tr_ui_button_panel' => ['button_row_label' => 'Builder panel']]],
                    'button_fixture_search' => get_option('default_category'),
                    'button_fixture_search_multiple' => [get_option('default_category')],
                ];

                return $values[$name] ?? null;
            }

            public function getFormFields()
            {
                return [];
            }

            public function oldStore($load_only_old)
            {
                return null;
            }
        }
    }

    $view = function () {
        $form = (new \TypeRocket\Elements\BaseForm())->setModel(new TrCoreUiFixtureModel());
        $options = ['Option A' => 'a', 'Option B' => 'b', 'Option C' => 'c'];

        echo '<div id="tr-core-ui-fixture" class="typerocket-container">';

        echo '<div id="fixture-fields">';
        echo $form->text('Fixture Text')->maxlength(40);
        echo $form->toggle('Fixture Toggle')->setText('Toggle text');
        echo $form->select('Fixture Select')->setOptions($options);
        echo $form->select('Fixture Chosen')->setOptions($options)->searchable(null, false, 1);
        echo $form->select('Fixture Chosen Multiple')->setOptions($options)->multiple()->searchable();
        echo $form->items('Fixture Items');
        echo $form->search('Fixture Search')->setPostTypeOptions('post');
        echo $form->repeater('Fixture Repeater')->setFields([
            $form->text('Row Title'),
        ]);
        echo '</div>';

        $left = \TypeRocket\Elements\Tabs::new()->layoutLeft();
        $left->tab('Tab One', 'admin-home', [$form->text('Tab One Text')]);
        $left->tab('Tab Two', 'admin-tools', [$form->text('Tab Two Text')]);

        echo '<div id="fixture-tabs-left">';
        $left->render();
        echo '</div>';

        $top = \TypeRocket\Elements\Tabs::new()->layoutTopEnclosed();
        $top->tab('Top One', 'admin-home', [$form->text('Top One Text')]);
        $top->tab('Top Two', 'admin-tools', [$form->text('Top Two Text')]);

        echo '<div id="fixture-tabs-top">';
        $top->render();
        echo '</div>';

        echo '</div>';
    };

    (new \TypeRocket\Register\Page('TrCoreUi', 'fixture', 'TR Core UI Fixture', ['view' => $view, 'menu' => 'TR Core UI Fixture']))
        ->addToRegistry();

    class TrCoreUiButtonPanel extends \TypeRocket\Template\Component
    {
        protected $title = 'Sample panel';

        public function thumbnail($url = null)
        {
            return includes_url('images/media/default.svg');
        }

        public function fields()
        {
            echo $this->form()->text('Button Row Label')->setLabel('Panel label');
        }
    }

    class TrCoreUiScrollTabs extends \TypeRocket\Elements\Fields\Field
    {
        protected function init()
        {
            $this->setType('fixture_tabs');
        }

        public function getString()
        {
            $form = $this->getForm();
            $tabs = tr_tabs()->layoutTop();
            $tabs->tab('Content', 'edit', [$form->text('Tab Content')]);
            $tabs->tab('Calls to Action', 'admin-links');
            $tabs->tab('Layout and Design', 'art');
            $tabs->tab('Advanced Settings', 'admin-generic', [$form->text('Tab Settings')]);
            return (string) $tabs;
        }
    }

    class TrCoreUiTabsPanel extends \TypeRocket\Template\Component
    {
        protected $title = 'Tabbed panel';

        public function fields()
        {
            echo $this->form()->custom(new TrCoreUiScrollTabs('Tab Strip'));
        }
    }

    add_filter('typerocket_component_class', static function ($class, $type) {
        return match ($type) {
            'tr_ui_button_panel' => TrCoreUiButtonPanel::class,
            'tr_ui_tabs_panel' => TrCoreUiTabsPanel::class,
            default => $class,
        };
    }, 10, 2);

    add_filter('typerocket_repeater_item_controls', static function ($controls, $field) {
        if (in_array($field->getName(), ['scroll_tab_rows', 'cards', 'sections', 'entries'], true)) {
            $controls['clone'] = [
                'class' => 'tr-repeater-clone tr-control-icon tr-control-icon-clone',
                'title' => 'Duplicate',
            ];
        }
        return $controls;
    }, 10, 2);

    $scrollTabs = static function () {
        $form = (new \TypeRocket\Elements\BaseForm())->setModel([
            'scroll_tab_rows' => [170000000001 => ['tab_content' => 'Saved content']],
        ]);
        echo '<div id="fixture-scroll-tabs" class="typerocket-container" style="max-width: 19rem">';
        echo $form->repeater('Scroll Tab Rows')->setFields([
            $form->custom(new TrCoreUiScrollTabs('Tab Strip')),
            $form->repeater('Nested Tab Rows')->setFields([$form->custom(new TrCoreUiScrollTabs('Nested Strip'))]),
        ]);
        echo $form->matrix('Scroll Tab Matrix')->setOptions(['tr_ui_tabs_panel']);
        echo '</div>';
    };

    (new \TypeRocket\Register\Page('TrCoreUi', 'scrolltabs', 'TR Scroll Tabs Fixture', ['view' => $scrollTabs]))
        ->addToRegistry();

    $repeaters = static function () {
        $values = isset($_GET['short_keys'])
            ? ['sections' => [0 => ['entries' => [0 => ['price' => '7']]]]]
            : ['sections' => [170000000001 => ['entries' => [170000000009 => []]]]];
        if (isset($_POST['tr_rows_nonce'])) {
            check_admin_referer('tr_rows', 'tr_rows_nonce');
            $values = map_deep(wp_unslash($_POST['tr'] ?? []), 'sanitize_textarea_field');
        }

        $form = (new \TypeRocket\Elements\BaseForm())->setModel($values);
        $form->setDebugStatus(false);
        $fields = static fn() => [
            $form->number('Price')->setBefore('$')->setAfter('/mo')->setHelp('Monthly price'),
            $form->password('Secret')->visibilityToggle(),
            $form->textarea('Notes')->autoSize(),
            $form->date('Launch')->clearable(),
            $form->radio('Category')->setOptions(['Product' => 'product', 'Service' => 'service'])->allowOther('Custom'),
            $form->color('Tint')->allowAlpha()->setDefault('#3858e980'),
            $form->image('Logo')->colorModes(),
            $form->image('Thumbnail'),
            $form->file('Download'),
            $form->search('Target')->setTaxonomyOptions('category'),
            $form->search('Links')->multiple()->setTaxonomyOptions('category'),
        ];

        // Stand-in image IDs exercise the saved previews without uploading files.
        $image = static fn($src, $id) => in_array((int) $id, [2147483001, 2147483002], true)
            ? [includes_url('images/w-logo-blue.png'), 150, 150, false] : $src;
        add_filter('wp_get_attachment_image_src', $image, 10, 2);
        try {
            echo '<form method="post" class="typerocket-container" id="tr-rows">';
            wp_nonce_field('tr_rows', 'tr_rows_nonce');
            echo $form->repeater('Sections')->showRowNumbers()->setFields([
                ...$fields(),
                $form->repeater('Entries')->showRowNumbers()->setFields($fields()),
            ]);
            echo '<button type="submit">Reload values</button></form>';
        } finally {
            remove_filter('wp_get_attachment_image_src', $image, 10);
        }
    };
    (new \TypeRocket\Register\Page('TrCoreUi', 'rows', 'TR Core Repeater Fields', ['view' => $repeaters]))
        ->addToRegistry();

    $controls = static function () {
        $values = ['cards' => [
            170000000001 => ['heading' => 'Design', 'category' => 'Illustration'],
            170000000009 => ['heading' => 'Engineering'],
        ]];
        if (isset($_POST['tr_controls_nonce'])) {
            check_admin_referer('tr_controls', 'tr_controls_nonce');
            $values = map_deep(wp_unslash($_POST['tr'] ?? []), 'sanitize_text_field');
        }
        $form = (new \TypeRocket\Elements\BaseForm())->setModel($values);
        $form->setDebugStatus(false);
        echo '<form method="post" id="tr-controls" class="typerocket-container" style="max-width:760px">';
        wp_nonce_field('tr_controls', 'tr_controls_nonce');
        echo $form->date('Launch')->clearable()->setDefault('24/05/2026');
        echo $form->password('Secret')->visibilityToggle();
        echo $form->textarea('Notes')->autoSize();
        echo $form->color('Overlay')->allowAlpha()->setDefault('#3858e980')->setPalette(['#3858e9', '#039379']);
        echo $form->repeater('Cards')->setLimit(4)->setTitle('Card')->showRowNumbers()->setFields([
            $form->text('Heading')->setTooltip('Use a short heading.'),
            $form->radio('Category')->setOptions(['Product' => 'product', 'Service' => 'service'])->allowOther(),
            $form->repeater('Details')->setFields([
                $form->date('Date')->clearable(),
                $form->text('Format')->setTooltip('For example, PDF.', 'Available formats'),
                $form->color('Tint')->allowAlpha(),
            ]),
        ]);
        echo '<button type="submit">Reload values</button></form>';
    };
    (new \TypeRocket\Register\Page('TrCoreUi', 'controls', 'TR Field Controls', ['view' => $controls]))
        ->addToRegistry();

    $buttons = static function () {
        $form = (new \TypeRocket\Elements\BaseForm())->setModel(new TrCoreUiFixtureModel());
        $locations = [
            'Incoming warehouse inventory' => 'a',
            'Overflow rack' => 'b',
            'Regional warehouse inventory' => 'c',
        ];

        echo '<div id="tr-core-ui-buttons" class="typerocket-container">';

        echo '<section id="fixture-compact-inputs"><h2>Compact inputs and selects</h2>';
        echo $form->text('Compact Text')->setLabel('Text with prefix and suffix')
            ->setBefore('LOT')->setAfter('US')->setDefault('001');
        echo $form->input('Compact Email')->setLabel('Email')->setTypeEmail()->setDefault('warehouse@example.test');
        echo $form->input('Compact Website')->setLabel('Website')->setTypeUrl();
        echo $form->input('Compact Phone')->setLabel('Telephone')->setTypeTel();
        echo $form->password('Compact Password')->setLabel('Password');
        echo $form->number('Compact Quantity')->setLabel('Quantity')->setDefault('12');
        echo $form->input('Compact Native Date')->setLabel('Native date')->setTypeDate();
        echo $form->time('Compact Time')->setLabel('Time');
        echo $form->input('Compact Date and Time')->setLabel('Date and time')->setTypeDateTime();
        echo $form->select('Compact Native Select')->setLabel('Native select')->setOptions($locations);
        echo $form->select('Compact Picker Chosen')->setLabel('Searchable select')->setOptions($locations)->searchable();
        echo $form->select('Compact Picker Multiple')->setLabel('Searchable multiple select')
            ->setOptions($locations)->multiple()->searchable();
        echo $form->textarea('Compact Notes')->setLabel('Multiline notes');
        echo '</section>';

        echo '<section id="fixture-button-media"><h2>Media and file pickers</h2>';
        echo $form->image('Button Fixture Image')->setLabel('Image');
        echo $form->file('Button Fixture File')->setLabel('File from the Media Library');
        echo $form->fileUpload('Button Fixture Upload')->setLabel('File input');
        echo '<p class="description">Select an image in the Media Library to reveal its Edit button.</p>';
        echo '</section>';

        echo '<section id="fixture-button-pickers"><h2>Color and date pickers</h2>';
        echo $form->color('Button Fixture Color')->setLabel('Color with a default')->setDefault('#3858e9')->setPalette(['#3858e9', '#00a32a']);
        echo $form->color('Button Fixture Custom Color')->setLabel('Color without a default');
        echo $form->date('Button Fixture Date')->setLabel('Date')->setFormatYearMonthDay()->setDefault('2026-12-17');
        echo '</section>';

        echo '<section id="fixture-button-lists"><h2>Items, search, and repeaters</h2>';
        echo $form->items('Button Fixture Items')->setLabel('Items')->setLimit(3);
        echo $form->search('Button Fixture Search')->setLabel('Single selection')->setTaxonomyOptions('category');
        echo $form->search('Button Fixture Search Multiple')->setLabel('Multiple selections')->multiple()->setTaxonomyOptions('category');
        echo $form->repeater('Button Fixture Repeater')->setLabel('Repeater')->setLimit(3)
            ->setFields([$form->text('Button Row Label')->setLabel('Row label')]);
        echo '</section>';

        echo '<section id="fixture-button-components"><h2>Matrix and Builder</h2>';
        echo $form->matrix('Button Fixture Matrix')->setLabel('Matrix')->setOptions(['tr_ui_button_panel']);
        echo $form->builder('Button Fixture Builder')->setLabel('Builder')->setOptions(['tr_ui_button_panel']);
        echo '</section>';

        echo '<section id="fixture-button-grid"><h2>Data Grid</h2>';
        echo $form->dataGrid('Button Fixture Grid')->setLabel('Inventory')->setColumns(['Item', 'Quantity'])->setCsvImportEnabled();
        $csv = admin_url('post-new.php?post_type=tr_ui_grid_csv&tr_dev_tools=off');
        echo '<p><a href="' . esc_url($csv) . '">Open the file-backed Data Grid demo</a> to try downloads and saved CSV revisions.</p>';
        echo '</section>';

        echo '<section id="fixture-button-editor"><h2>WordPress editor</h2>';
        echo $form->wpEditor('Button Fixture Editor')->setLabel('Content')
            ->setSetting('options', ['textarea_rows' => 4]);
        echo '</section>';

        echo '<section id="fixture-button-image-modes"><h2>Image variants</h2>';
        echo $form->image('Logo')->colorModes();
        echo '</section>';

        echo '<section id="fixture-button-submit"><h2>Default-size submit</h2>';
        echo $form->submit('Save example');
        echo '</section></div>';
    };

    (new \TypeRocket\Register\Page('TrCoreUi', 'buttons', 'TypeRocket Field Buttons', ['view' => $buttons]))
        ->addToRegistry();
}, 5);
