<?php
declare(strict_types=1);

namespace TypeRocket\tests\Fields;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TypeRocket\Core\Config;
use TypeRocket\Elements\BaseForm;
use TypeRocket\Interfaces\Formable;
use TypeRocket\Utility\DataGridValues;

class DataGridFieldTest extends TestCase
{
    public function testSavedValuesRenderAsOrdinaryGroupedInputs(): void
    {
        $model = $this->createStub(Formable::class);
        $model->method('getFieldValue')->willReturn([
            'columns' => ['Name', 'Quantity'],
            'rows' => [['A "quoted" <item>', 0], ['Second']],
        ]);

        $grid = (new BaseForm())->setModel($model)->dataGrid('Inventory')->setColumns(['Default']);
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $values = static function (string $name) use ($xpath): array {
            $inputs = $xpath->query('//input[@name="' . $name . '"]');
            return array_map(static fn ($input) => $input->getAttribute('value'), iterator_to_array($inputs));
        };

        $this->assertSame(['Name', 'Quantity'], $values('tr[inventory][columns][]'));
        $this->assertSame(['A "quoted" <item>', '0'], $values('tr[inventory][rows][0][]'));
        $this->assertSame(['Second', ''], $values('tr[inventory][rows][1][]'));
    }

    public function testHeaderRowAndColumnCanBeConfiguredWithoutChangingInputNames(): void
    {
        $model = $this->createStub(Formable::class);
        $model->method('getFieldValue')->willReturn([
            'columns' => ['Name', 'Quantity'],
            'rows' => [['Pencils', '12'], ['Folders', '8']],
        ]);

        $grid = (new BaseForm())->setModel($model)->dataGrid('Inventory')->setHeaderRow(false)->setHeaderColumn();
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $this->assertSame(0, $xpath->query('//*[@data-tr-grid-header-row]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-tr-grid-header-column="true"]')->length);
        $this->assertSame(1, $xpath->query('//thead')->length);
        $this->assertSame(0, $xpath->query('//thead//input')->length);
        $this->assertSame(
            ['A', 'B'],
            array_map(static fn ($item) => $item->textContent, iterator_to_array($xpath->query('//thead//*[@data-tr-grid-drag]')))
        );
        $this->assertSame(
            ['1', '2', '3'],
            array_map(static fn ($item) => $item->textContent, iterator_to_array($xpath->query('//tbody//*[@data-tr-grid-drag]')))
        );
        $this->assertSame(2, $xpath->query('//td[.//input[@name="tr[inventory][columns][]"]]')->length);

        $rowHeaders = $xpath->query('//tbody//td[@role="rowheader"]//input');
        $this->assertSame(
            ['Name', 'Pencils', 'Folders'],
            array_map(static fn ($input) => $input->getAttribute('value'), iterator_to_array($rowHeaders))
        );

        $this->assertSame(
            [
                'tr[inventory][columns][]',
                'tr[inventory][columns][]',
                'tr[inventory][rows][0][]',
                'tr[inventory][rows][0][]',
                'tr[inventory][rows][1][]',
                'tr[inventory][rows][1][]',
            ],
            array_map(static fn ($input) => $input->getAttribute('name'), iterator_to_array($xpath->query('//input[@name]')))
        );
    }

    public function testTypedDefaultsGiveNewGridsHeadingsAndColumnTypes(): void
    {
        $form = (new BaseForm())->setModel($this->createStub(Formable::class));
        $grid = $form->dataGrid('Inventory')->setColumns([
            'number',
            ['title' => 'Quantity', 'type' => 'number'],
            ['title' => 'Price', 'type' => 'money', 'currency' => 'EUR'],
        ]);
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $headings = $xpath->query('//input[@name="tr[inventory][columns][]"]');
        $selected = $xpath->query('//select[@name="tr[inventory][column_types][]"]//option[@selected]');
        $this->assertSame(['number', 'Quantity', 'Price'], array_map(static fn ($item) => $item->getAttribute('value'), iterator_to_array($headings)));
        $this->assertSame(['text', 'number', 'money:EUR'], array_map(static fn ($item) => $item->getAttribute('value'), iterator_to_array($selected)));
    }

    public function testSaveValidationMetadataOnlyAppearsWhenOptedIn(): void
    {
        $config = Config::getFromContainer();
        $property = new ReflectionProperty(Config::class, 'config');
        $previous = $property->getValue($config);
        $form = (new BaseForm())->setModel($this->createStub(Formable::class));
        $grid = $form->dataGrid('Inventory')->setHeaderRowLocked()
            ->setColumns(['Item', ['title' => 'Quantity', 'type' => 'number']]);

        try {
            foreach([false, true] as $enabled) {
                $fields = $enabled ? ['data_grid' => ['validate_on_save' => true]] : [];
                $property->setValue($config, array_replace($previous, ['fields' => $fields]));
                $html = new DOMDocument();
                $html->loadHTML($grid->getString());
                $xpath = new DOMXPath($html);

                $this->assertSame((int) $enabled, $xpath->query('//*[@data-tr-grid-validate-on-save="true"]')->length);
                $this->assertSame((int) $enabled, $xpath->query('//input[@name="tr[inventory][' . DataGridValues::MARKER . ']" and @value="header"]')->length);
                $this->assertSame((int) $enabled, $xpath->query('//input[@name="tr[inventory][' . DataGridValues::CONSTRAINTS . ']"]')->length);
                $this->assertSame(2, $xpath->query('//select[@name="tr[inventory][column_types][]"]')->length);
            }
        } finally {
            $property->setValue($config, $previous);
        }
    }

    public function testLockedHeadingAndDisabledInsertionsRenderForUntypedGrids(): void
    {
        $form = (new BaseForm())->setModel($this->createStub(Formable::class));
        $grid = $form->dataGrid('Inventory')->setColumns(['Item', 'Quantity'])
            ->setHeaderRowLocked()->setAllowAddRows(false)->setAllowAddColumns(false);
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $this->assertSame(1, $xpath->query('//*[@data-tr-grid-lock-header-row="true"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-tr-grid-allow-add-rows="false"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-tr-grid-allow-add-columns="false"]')->length);
        $this->assertSame(2, $xpath->query('//input[@name="tr[inventory][columns][]" and @type="hidden"]')->length);
        $this->assertSame(2, $xpath->query('//input[@name="tr[inventory][rows][0][]" and @type="text"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-tr-grid-action="add-row" or @data-tr-grid-action="add-column"][not(@disabled)]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-tr-grid-insert and not(@hidden)]')->length);
    }

    public function testHeaderRowAndColumnCanIndependentlyMakeCellsReadOnly(): void
    {
        $model = $this->createStub(Formable::class);
        $model->method('getFieldValue')->willReturn([
            'columns' => ["Region\r\n and &amp; <area>", 'Stock'],
            'rows' => [['North', '12'], ['South', '8']],
        ]);
        $grid = (new BaseForm())->setModel($model)->dataGrid('Inventory')->setHeaderColumn();

        foreach([
            [true, false, ['Region and &amp; <area>', 'Stock']],
            [false, true, ['Region and &amp; <area>', 'North', 'South']],
            [true, true, ['Region and &amp; <area>', 'Stock', 'North', 'South']],
        ] as [$rowReadOnly, $columnReadOnly, $expected]) {
            $grid->setHeaderRowReadOnly($rowReadOnly)->setHeaderColumnReadOnly($columnReadOnly);
            $html = new DOMDocument();
            $html->loadHTML($grid->getString());
            $xpath = new DOMXPath($html);

            $values = $xpath->query('//tbody//input[@type="hidden" and @name]');
            $this->assertSame($expected, array_map(static fn ($input) => $input->getAttribute('value'), iterator_to_array($values)));
            $labels = $xpath->query('//tbody//span[@class="tr-data-grid-read-only-value"]');
            $this->assertSame($expected, array_map(static fn ($label) => $label->textContent, iterator_to_array($labels)));
            $this->assertSame(0, $xpath->query('//tbody//span[@class="tr-data-grid-read-only-value"]/*')->length);
            $this->assertSame((int) $rowReadOnly, $xpath->query('//tbody//tr[1]//*[@data-tr-grid-action="remove-row"][@disabled]')->length);
            $this->assertSame((int) $columnReadOnly, $xpath->query('//thead//th[2]//*[@data-tr-grid-action="remove-column"][@disabled]')->length);
        }
    }

    public function testReadOnlyGridKeepsNamedHiddenValuesAndDisabledGridKeepsDisabledControls(): void
    {
        $grid = (new BaseForm())->setModel($this->createStub(Formable::class))->dataGrid('Inventory')
            ->setColumns(['Item'])
            ->setAttribute('readonly');
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $this->assertSame(2, $xpath->query('//tbody//input[@type="hidden" and @name and not(@disabled)]')->length);
        $this->assertSame(2, $xpath->query('//tbody//span[@class="tr-data-grid-read-only-value"]')->length);

        $grid->setAttribute('disabled');
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $this->assertSame(2, $xpath->query('//tbody//input[@type="text" and @disabled]')->length);
        $this->assertSame(0, $xpath->query('//tbody//span[@class="tr-data-grid-read-only-value"]')->length);
    }

    public function testStructureLockKeepsBodyCellsEditableAndIndexesConfigurable(): void
    {
        $grid = (new BaseForm())->setModel($this->createStub(Formable::class))->dataGrid('Scorecard')
            ->setColumns(['Tee', ['title' => 'Hole 1', 'type' => 'number']])
            ->setStructureLocked()
            ->setHeaderRowReadOnly()
            ->setShowRowIndex(false);
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $this->assertSame(1, $xpath->query('//*[@data-tr-grid-structure-locked="true"]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-tr-grid-show-row-index="false"]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-tr-grid-show-column-index]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-tr-grid-action and not(@disabled)]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-tr-grid-movable="true"]')->length);
        $this->assertSame(2, $xpath->query('//input[@name="tr[scorecard][rows][0][]" and not(@readonly or @disabled)]')->length);
        $this->assertSame(2, $xpath->query('//select[@name="tr[scorecard][column_types][]" and not(@disabled)]')->length);
    }

    public function testTypedDefaultsDoNotReinterpretSavedUntypedData(): void
    {
        $model = $this->createStub(Formable::class);
        $model->method('getFieldValue')->willReturn([
            'columns' => ['Old price'],
            'rows' => [['Call for price']],
        ]);
        $grid = (new BaseForm())->setModel($model)->dataGrid('Inventory')->setColumns([
            ['title' => 'Price', 'type' => 'money'],
        ]);
        $html = new DOMDocument();
        $html->loadHTML($grid->getString());
        $xpath = new DOMXPath($html);

        $this->assertSame(0, $xpath->query('//input[@name="tr[inventory][_tr_data_grid]"]')->length);
        $this->assertSame(0, $xpath->query('//select[@name="tr[inventory][column_types][]"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="tr[inventory][rows][0][]" and @value="Call for price"]')->length);
    }
}
