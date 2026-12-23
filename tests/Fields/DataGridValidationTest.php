<?php
declare(strict_types=1);

namespace TypeRocket\tests\Fields;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypeRocket\Exceptions\ModelException;
use TypeRocket\Utility\DataGridValues;
use TypeRocket\Utility\Validator;
use TypeRocket\Utility\Validators\DataGridValidator;

class DataGridValidationTest extends TestCase
{
    public function testProvisioningLeavesRecursiveProgrammaticDataIntact(): void
    {
        $other = ['label' => 'Other field'];
        $other['self'] = &$other;

        $actual = DataGridValues::provisionFields(['other' => $other]);

        $this->assertSame('Other field', $actual['other']['self']['label']);
    }

    public function testGridProvisioningNormalizesMarkedNestedGrids(): void
    {
        $group = [
            'typed' => [
                DataGridValues::MARKER => 'header',
                'columns' => ['Name', 'Number of items', 'Price in US dollars'],
                'rows' => [["A\nB", ' +.5 ', '0012.3'], ['Downtown', ' ', '']],
                'column_types' => ['text', 'number', 'money:USD'],
            ],
            'legacy' => [
                'columns' => ['Title', 'Value'],
                'rows' => [['Some text']],
            ],
            'data' => [
                DataGridValues::MARKER => 'data',
                'columns' => ['-001', '42'],
                'rows' => [['2.3', '7']],
                'column_types' => ['number', 'money:JPY'],
            ],
            'all_text' => [
                DataGridValues::MARKER => 'data',
                'columns' => ['Any text'],
                'rows' => [['a number: 3e5']],
                'column_types' => ['text'],
            ],
        ];
        $fields = ['repeater' => [412345 => ['inner' => [876543 => $group]]]];
        $actual = DataGridValues::provisionFields($fields)['repeater'][412345]['inner'][876543];

        $this->assertSame([
            'columns' => $group['typed']['columns'],
            'rows' => [["A\nB", '+.5', '12.30'], ['Downtown', '', '']],
            'column_types' => $group['typed']['column_types'],
        ], $actual['typed']);
        $this->assertSame($group['legacy'], $actual['legacy']);
        $this->assertSame([
            'columns' => ['-001', '42'],
            'rows' => [['2.3', '7']],
            'column_types' => ['number', 'money:JPY'],
        ], $actual['data']);
        $this->assertSame([
            'columns' => ['Any text'],
            'rows' => [['a number: 3e5']],
            'column_types' => ['text'],
        ], $actual['all_text']);
    }

    #[DataProvider('invalidGridValues')]
    public function testGridProvisioningRejectsMalformedTypedGrids(array $override, string $message): void
    {
        $grid = array_replace([
            DataGridValues::MARKER => 'header',
            'columns' => ['Price'],
            'rows' => [['1']],
            'column_types' => ['money:USD'],
        ], $override);

        $this->expectException(ModelException::class);
        $this->expectExceptionMessage($message);
        DataGridValues::provisionFields(['nested' => [['grid' => $grid]]]);
    }

    public static function invalidGridValues(): array
    {
        return [
            'currency precision' => [['rows' => [['12.345']]], 'row 2, column 1'],
            'unknown currency' => [['column_types' => ['money:ZZZ']], 'unsupported type or currency'],
            'unknown type' => [['column_types' => ['callback']], 'unsupported type or currency'],
            'wrong number of types' => [['column_types' => ['text', 'number']], 'a type for each column'],
            'wrong width' => [['rows' => [['1', '2']]], 'row 2 does not match'],
            'data first row follows type' => [[
                DataGridValues::MARKER => 'data',
                'columns' => ['Price'],
                'column_types' => ['number'],
            ], 'row 1, column 1'],
            'no number exponents' => [['rows' => [['2e6']], 'column_types' => ['number']], 'row 2, column 1'],
            'no array cells' => [['rows' => [[['1']]]], 'a single value'],
            'unknown transport mode' => [[DataGridValues::MARKER => 'unknown'], 'submission is incomplete'],
        ];
    }

    public function testLockedHeaderAllowsColumnsToMoveBeRemovedOrBeAddedWithBlankHeadings(): void
    {
        $value = [
            'columns' => ['Quantity', ''],
            'rows' => [['2.00', 'Pencils']],
            'column_types' => ['number', 'text'],
        ];
        $grid = $value + [
            DataGridValues::MARKER => 'header',
            DataGridValues::CONSTRAINTS => DataGridValues::signConstraints(true, ['Item', 'Quantity'], null, null),
        ];
        $actual = DataGridValues::provisionFields(['items' => [17 => ['grid' => $grid]]]);

        $this->assertSame($value, $actual['items'][17]['grid']);
        $this->assertTrue(Validator::new(['grid' => 'data_grid'], ['grid' => $grid])->validate());
    }

    public function testReadOnlyHeaderColumnCarriesItsValuesWhenRowsChangePosition(): void
    {
        $value = [
            'columns' => ['South', '8'],
            'rows' => [['', '7'], ['North', '12']],
        ];
        $grid = $value + [
            DataGridValues::CONSTRAINTS => DataGridValues::signConstraints(false, null, null, null, ['North', 'East', 'South']),
        ];

        $this->assertSame(['grid' => $value], DataGridValues::provisionFields(['grid' => $grid]));
        $this->assertTrue(Validator::new(['grid' => 'data_grid'], ['grid' => $grid])->validate());

        $grid['rows'][0][0] = 'Edited';
        $this->expectException(ModelException::class);
        $this->expectExceptionMessage('header column is read-only');
        DataGridValues::provisionFields(['grid' => $grid]);
    }

    public function testReadOnlyHeadersKeepTheirSharedCellInPlace(): void
    {
        $value = ['columns' => ['Region', 'Stock'], 'rows' => [['North', '12']]];
        $constraints = ['headings' => ['Region', 'Stock'], 'rowHeadings' => ['Region', 'North']];
        $rule = new DataGridValidator($constraints);
        $rules = ['grid' => $rule];

        $this->assertTrue(Validator::new($rules, ['grid' => $value])->validate());
        $value['columns'] = ['Stock', 'Region'];
        $value['rows'] = [['North', '12'], ['', '14']];
        $this->assertFalse(Validator::new($rules, ['grid' => $value])->validate());
    }

    public function testLockedGridPreservesDimensionsAndHeadingOrderWithEditableTypedCells(): void
    {
        $value = [
            'columns' => ['Tee', '1', '2'],
            'rows' => [['Blue', '5', '3'], ['Red', '4', '4']],
            'column_types' => ['number', 'number', 'number'],
        ];
        $grid = $value + [
            DataGridValues::MARKER => 'header',
            DataGridValues::CONSTRAINTS => DataGridValues::signConstraints(
                true, ['Tee', '1', '2'], 2, 3, ['Tee', 'Blue', 'Red'], 2, 3, true
            ),
        ];
        $this->assertSame(['grid' => $value], DataGridValues::provisionFields(['grid' => $grid]));

        $rules = ['grid' => 'data_grid'];
        foreach([
            ['columns' => ['Tee', '2', '1']],
            ['rows' => array_reverse($grid['rows'])],
            ['rows' => [$grid['rows'][0]]],
            ['rows' => [$grid['rows'][0], ['Red', '4', '4', '8']]],
            ['columns' => ['Tee', '1'], 'column_types' => ['number', 'number'], 'rows' => [['Blue', '5'], ['Red', '4']]],
        ] as $changed) {
            $this->assertFalse(Validator::new($rules, ['grid' => $changed + $grid])->validate());
        }
        $this->assertFalse(Validator::new($rules, ['grid' => $value])->validate());
    }

    public function testMinimumDimensionsAllowAddingButRejectRemovingRowsOrColumns(): void
    {
        $rules = ['grid' => new DataGridValidator(['rowMinimum' => 2, 'columnMinimum' => 2])];
        $grid = ['columns' => ['Item', 'Quantity'], 'rows' => [['Pencils', '5'], ['Folders', '4']]];
        $this->assertTrue(Validator::new($rules, ['grid' => $grid])->validate());
        $this->assertFalse(Validator::new($rules, ['grid' => ['rows' => [['Pencils', '5']]] + $grid])->validate());
        $this->assertFalse(Validator::new($rules, ['grid' => ['columns' => ['Item']] + $grid])->validate());
        $this->assertFalse(Validator::new($rules, ['grid' => ['rows' => [['Pencils', '5'], ['Folders']]] + $grid])->validate());
        $grid['columns'][] = 'Price';
        $grid['rows'][] = ['Markers', '3', '1.28'];
        $this->assertTrue(Validator::new($rules, ['grid' => $grid])->validate());
    }

    #[DataProvider('invalidConstrainedGridValues')]
    public function testProvisioningAndValidatorRejectInvalidConstrainedGridValues(array $override, string $message): void
    {
        $grid = array_replace([
            'columns' => ['Item', 'Quantity'],
            'rows' => [['Pencils', '1']],
            DataGridValues::CONSTRAINTS => DataGridValues::signConstraints(true, ['Item', 'Quantity'], 1, 2),
        ], $override);
        $validation = Validator::new(['grid' => 'data_grid'], ['grid' => $grid])->validate(true);

        $this->assertTrue($validation->failed());
        $this->assertStringContainsString($message, $validation->getErrorField('grid'));

        $this->expectException(ModelException::class);
        $this->expectExceptionMessage($message);
        DataGridValues::provisionFields(['items' => [['grid' => $grid]]]);
    }

    public static function invalidConstrainedGridValues(): array
    {
        return [
            'edited heading' => [['columns' => ['Item', 'Count']], 'header row is locked'],
            'duplicate heading' => [['columns' => ['Item', 'Item']], 'header row is locked'],
            'added row' => [['rows' => [['Pencils', '1'], ['Folders', '2']]], 'Rows cannot be added'],
            'added column' => [['columns' => ['Item', 'Quantity', '']], 'Columns cannot be added'],
            'added cell' => [['rows' => [['Pencils', '1', 'Warehouse']]], 'Columns cannot be added'],
            'invalid signature' => [[DataGridValues::CONSTRAINTS => 'e30=.bad'], 'invalid constraints'],
        ];
    }

    public function testTrustedValidatorConstraintsApplyWithoutAFormClaim(): void
    {
        $rule = new DataGridValidator(['headings' => ['Item'], 'rowLimit' => 1, 'columnLimit' => 1]);
        $value = ['columns' => ['Item'], 'rows' => [['Pencils']]];
        $rules = ['grid' => $rule];

        $this->assertTrue(Validator::new($rules, ['grid' => $value])->validate());
        $this->assertFalse(Validator::new($rules, ['grid' => ['columns' => ['Quantity']] + $value])->validate());
        $this->assertFalse(Validator::new($rules, ['grid' => ['rows' => [['Pencils'], ['Folders']]] + $value])->validate());

        $value['rows'][] = ['Folders'];
        $value[DataGridValues::CONSTRAINTS] = DataGridValues::signConstraints(true, ['Item'], 5, 1);
        $this->assertFalse(Validator::new($rules, ['grid' => $value])->validate());
    }

    public function testOptionalGridsReportOnlyTheInvalidMatrixPanelAndRepeaterRow(): void
    {
        $grid = ['columns' => ['Cost'], 'rows' => [['0']], 'column_types' => ['money:USD']];
        $bad = ['rows' => [['1.234']]] + $grid;
        $panels = [
            0 => ['stock' => ['batches' => [0 => ['prices' => $grid], 79 => ['prices' => $bad]]]],
            4 => ['stock' => ['batches' => []]],
            5 => ['stock' => ['batches' => [79 => ['label' => 'No grid']]]],
            81 => ['stock' => ['batches' => [79 => ['prices' => $grid]]]],
        ];
        $rules = ['settings.panels.?.stock.batches.?.prices' => '?data_grid'];
        $validation = Validator::new($rules, ['settings' => ['panels' => $panels]])->validate(true);

        $this->assertSame(['settings.panels.0.stock.batches.79.prices'], array_keys($validation->getErrorFields()));
        $this->assertStringContainsString('row 2, column 1', $validation->getErrorField('settings.panels.0.stock.batches.79.prices'));
        $passes = $validation->getPasses();
        $this->assertSame($grid, $passes['settings.panels.0.stock.batches.0.prices:data_grid']);
        $this->assertSame($grid, $passes['settings.panels.81.stock.batches.79.prices:data_grid']);
    }

    public function testMatrixProvisioningKeepsSparseKeysAndColumnModesLocalToEachGrid(): void
    {
        $typed = [
            DataGridValues::MARKER => 'header',
            DataGridValues::CONSTRAINTS => DataGridValues::signConstraints(true, ['Cost'], 1, 1),
            'columns' => ['Cost'], 'rows' => [['0']], 'column_types' => ['money:USD'],
        ];
        $data = [
            DataGridValues::MARKER => 'data',
            'columns' => ['3.1'], 'rows' => [['2']], 'column_types' => ['money:EUR'],
        ];
        $panels = [
            55 => ['stock' => ['prices' => $typed, 'batches' => [92 => ['prices' => $data], 0 => ['prices' => $typed]]]],
            0 => ['copy' => ['batches' => [92 => ['prices' => $typed]]]],
            9 => ['intro' => ['title' => '0']],
        ];

        $saved = DataGridValues::provisionFields(['panels' => $panels])['panels'];
        $expected = ['columns' => ['Cost'], 'rows' => [['0.00']], 'column_types' => ['money:USD']];
        $this->assertSame([55, 0, 9], array_keys($saved));
        $this->assertSame([92, 0], array_keys($saved[55]['stock']['batches']));
        $this->assertSame($expected, $saved[55]['stock']['prices']);
        $this->assertSame($expected, $saved[55]['stock']['batches'][0]['prices']);
        $this->assertSame($expected, $saved[0]['copy']['batches'][92]['prices']);
        $this->assertSame([
            'columns' => ['3.10'], 'rows' => [['2.00']], 'column_types' => ['money:EUR'],
        ], $saved[55]['stock']['batches'][92]['prices']);
        $this->assertSame($panels[9], $saved[9]);
    }

    public function testMoneyAndGridRulesUseTheValidatorMap(): void
    {
        $this->assertTrue(Validator::new(['value' => 'money'], ['value' => '1.20'])->validate());
        $this->assertTrue(Validator::new(['value' => 'money:JPY'], ['value' => '42'])->validate());
        $this->assertFalse(Validator::new(['value' => 'money:JPY'], ['value' => '42.1'])->validate());
        $this->assertTrue(Validator::new(['value' => '?money'], ['value' => ''])->validate());
        $this->assertFalse(Validator::new(['value' => '?money'], ['value' => ['1', '']])->validate());

        $data = ['columns' => ['Price'], 'rows' => [['2']], 'column_types' => ['money:USD']];
        $fields = ['items' => [['grid' => $data]]];
        $this->assertTrue(Validator::new(['items.*.grid' => 'data_grid'], $fields)->validate());
        $invalid = Validator::new(['items.*.grid' => 'data_grid:data'], $fields)->validate(true);
        $this->assertTrue($invalid->failed());
        $this->assertStringContainsString('row 1, column 1', $invalid->getErrorField('items.0.grid'));

        $legacy = ['columns' => ['Item', 'Quantity'], 'rows' => [['Some text']]];
        $this->assertTrue(Validator::new(['grid' => 'data_grid'], ['grid' => $legacy])->validate());
        $this->assertTrue(Validator::new(['grid' => '?data_grid'], [])->validate());
        $this->assertFalse(Validator::new(['grid' => '?data_grid'], ['grid' => ['columns' => ['']]])->validate());
    }
}
