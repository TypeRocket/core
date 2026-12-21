<?php

namespace Http;

use PHPUnit\Framework\TestCase;

class FormLocatorTest extends TestCase
{
    public function testSeparateBuilderRequestsKeepBothComponentValues(): void
    {
        $first = $this->builderFieldName();
        $second = $this->builderFieldName();

        parse_str(rawurlencode($first) . '=First&' . rawurlencode($second) . '=Second', $submitted);

        $rows = $submitted['custom']['settings']['builder'];
        $this->assertCount(2, $rows);
        $this->assertSame(['First', 'Second'], array_column(array_column($rows, 'content'), 'headline'));
    }

    private function builderFieldName(): string
    {
        // A fresh PHP process resets WordPress's request-local ID counter.
        $request = <<<'PHP'
            namespace TypeRocket\Utility {
                function time(): int
                {
                    return 1700000000;
                }
            }

            namespace {
                define('DISABLE_WP_CRON', true);
                require $argv[1] . '/wp-load.php';

                $_POST = ['form_group' => 'settings', '_tr_form_prefix' => 'custom'];
                $form = (new \TypeRocket\Http\Rewrites\FormLocator())->getForm('builder', 'content');
                echo $form->text('Headline')->getNameAttributeString();
            }
            PHP;

        $process = proc_open([PHP_BINARY, '-r', $request, BASE_WP], [
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ], $pipes);

        $this->assertIsResource($process);
        $name = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame(0, proc_close($process), $name);
        $this->assertMatchesRegularExpression('/^custom\[settings\]\[builder\]\[1700000000\d+\]\[content\]\[headline\]$/', $name);

        return $name;
    }
}
