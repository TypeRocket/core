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
}, 5);
