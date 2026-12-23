<?php
/**
 * TypeRocket data grid preview and browser test fixture (must-use plugin).
 *
 * Copy to wordpress/wp-content/mu-plugins/ on a local test site.
 */

use TypeRocket\Elements\BaseForm;
use TypeRocket\Exceptions\ModelException;
use TypeRocket\Models\WPOption;
use TypeRocket\Models\WPPost;
use TypeRocket\Register\MetaBox;
use TypeRocket\Utility\Arr;
use TypeRocket\Utility\DataGridValues;
use TypeRocket\Utility\Validator;

if (!defined('ABSPATH')) {
    exit;
}

function tr_ui_golf_scorecard_columns(): array
{
    return [
        ['title' => 'Tee', 'type' => 'text'],
        ...array_map(static fn(int $hole): array => ['title' => (string) $hole, 'type' => 'number'], range(1, 18)),
    ];
}

function tr_ui_grid_clone_control(array $controls): array
{
    $controls['clone'] ??= [
        'class' => 'tr-repeater-clone tr-control-icon tr-control-icon-clone',
        'title' => 'Duplicate',
    ];
    return $controls;
}

add_action('init', static function () {
    $fixture = [
        'public' => false,
        'show_ui' => true,
        'show_in_menu' => false,
        'supports' => ['title'],
        'delete_with_user' => true,
    ];
    register_post_type('tr_ui_data_grid', ['label' => 'Data Grid Fixtures'] + $fixture);
    register_post_type('tr_ui_grid_matrix', ['label' => 'Matrix Grid Fixture'] + $fixture);

    // Exercise duplication even when the optional Pro controls are absent.
    add_filter('typerocket_repeater_item_controls', static function ($controls, $field) {
        if (in_array($field->getName(), ['fixture_deep_groups', 'fixture_deep_entries', 'fixture_optional_entries', 'fixture_batches'], true)) {
            return tr_ui_grid_clone_control($controls);
        }
        return $controls;
    }, 10, 2);

    register_post_type('tr_ui_grid_repeater', ['label' => 'Nested Data Grid Fixture'] + $fixture);
    register_post_type('tr_ui_grid_types', ['label' => 'Typed Data Grid Fixture'] + $fixture);
    register_post_type('tr_ui_grid_invalid', ['label' => 'Invalid Data Grid Fixture'] + $fixture);
    register_post_type('tr_ui_grid_csv', ['label' => 'CSV Data Grid Fixture'] + $fixture);
});

add_action('admin_menu', static function () {
    add_management_page('CSV Grid Options', 'CSV Grid Options', 'manage_options', 'tr-ui-csv-options', static function () {
        $record = 'tr_ui_csv_options_' . get_current_user_id();
        $form = (new BaseForm(WPOption::class, 'update'))->setMethod('PUT')->useRest()->useAjax()
            ->setGroup($record);
        echo '<div id="tr-grid-csv-options">';
        echo $form->open();
        echo $form->dataGrid('Inventory')->storeAsCsv()->setColumns(['Item']);
        echo $form->close('Save CSV options');
        echo '</div>';
    });
});

add_action('delete_user', static function ($userId) {
    delete_option('tr_ui_csv_options_' . $userId);
});

// Seed each new draft once, then let the regular TypeRocket post save take over.
add_action('wp_after_insert_post', static function (int $postId, WP_Post $post, bool $update) {
    if ($update) {
        return;
    }

    if ($post->post_type === 'tr_ui_grid_invalid') {
        update_post_meta($postId, 'fixture_invalid_typed_grid', [
            'columns' => ['Item', 'Quantity', 'Price'],
            'column_types' => ['text', 'number', 'money:USD'],
            'rows' => [['Pencils', 'a dozen', '12.345']],
        ]);
        return;
    }

    if ($post->post_type === 'tr_ui_grid_types') {
        update_post_meta($postId, 'fixture_locked_header_and_header_column', [
            'columns' => ['Region', 'Inventory'],
            'rows' => [['North', '12'], ['South', '8']],
        ]);
        update_post_meta($postId, 'fixture_row_additions_disabled', [
            'columns' => ['Phase', 'Status'],
            'rows' => [['Planning', 'Complete'], ['Delivery', 'Pending']],
        ]);
        $deliveryNotes = [
            'columns' => ['Region', 'Notes'],
            'rows' => [
                ['North', 'The delivery arrived ahead of schedule. Check the intake list against the invoice and set aside any damaged boxes for the afternoon inventory review.'],
                ['South', 'Ready for delivery'],
            ],
        ];
        update_post_meta($postId, 'fixture_read_only_header_column', $deliveryNotes);
        update_post_meta($postId, 'fixture_grid_without_wrap', $deliveryNotes);
        update_post_meta($postId, 'fixture_read_only_headers', [
            'columns' => ['Phase', 'Review notes'],
            'rows' => [['Planning', 'Review pending']],
        ]);
        $scorecardColumns = tr_ui_golf_scorecard_columns();
        update_post_meta($postId, 'fixture_golf_scorecard', [
            'columns' => array_column($scorecardColumns, 'title'),
            'column_types' => array_column($scorecardColumns, 'type'),
            'rows' => [
                ['Blue', 405, 392, 182, 530, 420, 175, 440, 382, 545, 410, 358, 195, 495, 385, 168, 440, 532, 415],
                ['White', 380, 367, 164, 505, 395, 152, 415, 357, 518, 384, 333, 171, 470, 360, 145, 414, 505, 390],
                ['Red', 345, 334, 145, 455, 358, 127, 370, 328, 472, 342, 300, 143, 423, 324, 124, 374, 462, 350],
            ],
        ]);
        return;
    }

    if ($post->post_type !== 'tr_ui_data_grid') {
        return;
    }

    update_post_meta($postId, 'fixture_grid', [
        'columns' => ['Item', 'Quantity'],
        'rows' => [['Pencils', '12'], ['Folders', '8']],
    ]);
    update_post_meta($postId, 'fixture_grid_groups', [
        1710000000001 => [
            'fixture_group_title' => 'North',
            'fixture_nested_grid' => [
                'columns' => ['Product', 'Units'],
                'rows' => [['Pens', '4']],
            ],
        ],
        1710000000002 => [
            'fixture_group_title' => 'South',
            'fixture_nested_grid' => [
                'columns' => ['Product', 'Units'],
                'rows' => [['Erasers', '6']],
            ],
        ],
    ]);
}, 10, 3);

add_filter('typerocket_model_provision_fields', static function (array $fields, $model): array {
    if(!$model instanceof WPPost) {
        return $fields;
    }

    // The form group becomes the first segment. Each ? matches a Repeater row key.
    $rules = match ($model->getPostType()) {
        'tr_ui_grid_types' => [
            'fixture_typed_grid' => '?data_grid',
            'fixture_typed_groups.?.fixture_typed_nested' => '?data_grid',
        ],
        'tr_ui_grid_invalid' => ['fixture_invalid_typed_grid' => '?data_grid'],
        'tr_ui_grid_repeater' => [
            'fixture_settings.fixture_optional_groups.?.fixture_optional_entries.?.fixture_optional_grid' => '?data_grid',
        ],
        default => [],
    };
    if(!$rules) {
        return $fields;
    }

    $validator = Validator::new($rules, $fields)->validate(true);
    if($validator->failed()) {
        throw new ModelException(implode(' ', $validator->getErrorFields()));
    }

    foreach($validator->getPasses() as $key => $value) {
        [$path, $rule] = array_pad(explode(':', $key, 2), 2, null);
        if($rule === 'data_grid' && is_array($value)) {
            $fields = Arr::set($path, $fields, DataGridValues::normalize($value));
        }
    }

    return $fields;
}, 10, 2);

add_action('typerocket_loaded', static function () {
    class TrUiGridPanel extends \TypeRocket\Template\Component
    {
        protected $title = 'Stock panel';

        public function feature($name)
        {
            return $name === 'cloneable' ? true : parent::feature($name);
        }

        public function fields()
        {
            $form = $this->form();
            echo $form->dataGrid('Fixture Stock')->setColumns(['SKU', 'Count']);
            echo $form->repeater('Fixture Batches')->setFields([
                $form->dataGrid('Fixture Batch')->setColumns(['Lot', 'Units']),
            ]);
        }
    }

    add_filter('typerocket_component_class', static function ($class, $type) {
        if ($type !== 'tr_ui_grid_panel') {
            return $class;
        }
        add_filter('typerocket_component_item_controls', 'tr_ui_grid_clone_control');
        return TrUiGridPanel::class;
    }, 10, 2);

    MetaBox::add('Matrix Grid Preview', 'tr_ui_grid_matrix')->setCallback(static function () {
        global $post;
        echo (new BaseForm($post))->group('stock_settings')->matrix('Panels')->setOptions(['tr_ui_grid_panel']);
    });

    tr_data_grid_csv_context('ui_csv_post', 'post', [
        'post_type' => 'tr_ui_grid_csv',
        'fields' => ['inventory', 'csv_settings'],
    ]);
    tr_data_grid_csv_context('ui_csv_options', 'option', [
        'fields' => ['tr_ui_csv_options_' . get_current_user_id()],
    ]);

    MetaBox::add('CSV Data Grid Preview', 'tr_ui_grid_csv')->setCallback(static function () {
        $form = tr_form();
        echo '<div id="tr-grid-csv-standalone">';
        echo $form->dataGrid('Inventory')->storeAsCsv()->setColumns(['Item', 'Value']);
        echo '</div>';

        $grouped = tr_form()->group('csv_settings');
        $entries = $grouped->repeater('Entries')->setFields([
            $grouped->dataGrid('Prices')->storeAsCsv('prices.csv')
                ->setCsvLimits(3, 4)->setColumns(['Item', 'Value']),
        ]);
        echo '<div id="tr-grid-csv-repeater">';
        echo $grouped->repeater('Groups')->setFields([
            $grouped->text('Name'),
            $entries,
        ]);
        echo '</div>';

        echo '<div id="tr-grid-csv-import-only">';
        echo $form->dataGrid('Database Inventory')->setCsvImportEnabled()->setColumns([
            'Item',
            ['title' => 'Quantity', 'type' => 'number'],
        ]);
        echo '</div>';
    });

    MetaBox::add('Data Grid Validation Preview', 'tr_ui_grid_invalid')->setCallback(static function () {
        global $post;

        $form = new BaseForm($post);

        echo '<div id="tr-grid-existing-errors">';
        echo $form->dataGrid('Fixture Invalid Typed Grid')->setColumns([
            'Item',
            ['title' => 'Quantity', 'type' => 'number'],
            ['title' => 'Price', 'type' => 'money', 'currency' => 'USD'],
        ]);
        echo '</div>';
    });

    MetaBox::add('Data Grid Preview', 'tr_ui_data_grid')->setCallback(static function () {
        global $post;

        $form = new BaseForm($post);

        echo '<div id="tr-grid-standalone">';
        echo $form->dataGrid('Fixture Grid')->setColumns(['Item', 'Quantity']);
        echo '</div>';

        echo '<div id="tr-grid-nested">';
        echo $form->repeater('Fixture Grid Groups')->setFields([
            $form->text('Fixture Group Title'),
            $form->dataGrid('Fixture Nested Grid')->setColumns(['Product', 'Units'])->setHeaderRow(false)->setHeaderColumn(),
        ]);
        echo '</div>';
    });

    MetaBox::add('Nested Data Grid Preview', 'tr_ui_grid_repeater')->setCallback(static function () {
        global $post;

        $form = new BaseForm($post);
        $inner = $form->repeater('Fixture Deep Entries')->appendToSectionClasses('tr-grid-deep-inner')->setFields([
            $form->text('Fixture Deep Entry Title'),
            $form->dataGrid('Fixture Deep Counts')->appendToSectionClasses('tr-grid-deep-counts')->setColumns(['Item', 'Count']),
            $form->dataGrid('Fixture Deep Notes')->appendToSectionClasses('tr-grid-deep-notes')->setColumns(['Date', 'Note'])->setHeaderRow(false),
        ]);

        echo $form->repeater('Fixture Deep Groups')->appendToSectionClasses('tr-grid-deep-outer')->setFields([
            $form->text('Fixture Deep Group Title'),
            $form->dataGrid('Fixture Deep Inventory')->appendToSectionClasses('tr-grid-deep-inventory')->setColumns(['SKU', 'Stock']),
            $form->dataGrid('Fixture Deep Capacity')->appendToSectionClasses('tr-grid-deep-capacity'),
            $inner,
        ]);

        $grouped = (new BaseForm($post))->group('fixture_settings');
        $optionalEntries = $grouped->repeater('Fixture Optional Entries')->setFields([
            $grouped->text('Fixture Optional Entry Title'),
            $grouped->dataGrid('Fixture Optional Grid')->setColumns([
                'Item',
                ['title' => 'Amount', 'type' => 'money', 'currency' => 'USD'],
            ]),
        ]);

        echo '<div id="tr-grid-grouped-optional">';
        echo $grouped->repeater('Fixture Optional Groups')->setFields([$optionalEntries]);
        echo '</div>';
    });

    MetaBox::add('Typed Data Grid Preview', 'tr_ui_grid_types')->setCallback(static function () {
        global $post;

        $form = new BaseForm($post);

        echo '<div id="tr-grid-typed-standalone">';
        echo $form->dataGrid('Fixture Typed Grid')->setColumns([
            'Item',
            ['title' => 'Quantity', 'type' => 'number'],
            ['title' => 'Price', 'type' => 'money', 'currency' => 'USD'],
        ]);
        echo '</div>';

        echo '<div id="tr-grid-locked-header">';
        echo $form->dataGrid('Fixture Locked Header and Header Column')
            ->setColumns(['Region', 'Inventory'])
            ->setHeaderColumn()
            ->setHeaderRowLocked()
            ->setAllowAddColumns(false);
        echo '</div>';

        echo '<div id="tr-grid-no-row-additions">';
        echo $form->dataGrid('Fixture Row Additions Disabled')
            ->setColumns(['Phase', 'Status'])
            ->setAllowAddRows(false)
            ->setAllowRemoveRows(false)
            ->setShowColumnIndex(false);
        echo '</div>';

        echo '<div id="tr-grid-wrap-comparison" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); gap: 16px;">';
        echo '<div id="tr-grid-readonly-column">';
        echo $form->dataGrid('Fixture Read Only Header Column')
            ->setLabel('Wrap available')
            ->setColumns(['Region', 'Notes'])
            ->setAttribute('style', '--tr-data-grid-column-min-width: 5rem;')
            ->setHeaderColumn()
            ->setHeaderColumnReadOnly()
            ->setAllowRemoveColumns(false);
        echo '</div>';

        echo '<div id="tr-grid-no-wrap">';
        echo $form->dataGrid('Fixture Grid Without Wrap')
            ->setLabel('Wrap disabled')
            ->setColumns(['Region', 'Notes'])
            ->setAttribute('style', '--tr-data-grid-column-min-width: 5rem;')
            ->setHeaderColumn()
            ->setHeaderColumnReadOnly()
            ->setAllowRemoveColumns(false)
            ->setWrapTextEnabled(false);
        echo '</div></div>';

        echo '<div id="tr-grid-readonly-headers">';
        echo $form->dataGrid('Fixture Read Only Headers')
            ->setColumns(['Phase', 'Review notes'])
            ->setHeaderColumn()
            ->setHeaderRowReadOnly()
            ->setHeaderColumnReadOnly();
        echo '</div>';

        echo '<div id="tr-grid-golf-scorecard">';
        echo $form->dataGrid('Fixture Golf Scorecard')
            ->setColumns(tr_ui_golf_scorecard_columns())
            ->setHelp("Enter each hole's distance in yards.")
            ->setAttribute('style', '--tr-data-grid-column-min-width: 3.5rem;')
            ->setHeaderColumn()
            ->setHeaderRowReadOnly()
            ->setHeaderColumnReadOnly()
            ->setStructureLocked()
            ->setShowRowIndex(false)
            ->setShowColumnIndex(false)
            ->setWrapTextEnabled(false);
        echo '</div>';

        echo '<div id="tr-grid-typed-nested">';
        echo $form->repeater('Fixture Typed Groups')->setFields([
            $form->text('Fixture Typed Group Title'),
            $form->dataGrid('Fixture Typed Nested')
                ->appendToSectionClasses('tr-grid-typed-nested-field')
                ->setColumns(['Service', ['title' => 'Amount', 'type' => 'money', 'currency' => 'EUR']])
                ->setHeaderRowReadOnly()
                ->setAllowAddColumns(false),
            $form->dataGrid('Fixture Plain Nested')->appendToSectionClasses('tr-grid-typed-plain-field')->setColumns(['Note']),
        ]);
        echo '</div>';
    });
}, 5);
