<?php
declare(strict_types=1);

namespace Http;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Output\BufferedOutput;
use TypeRocket\Console\Commands\InspectPostType;
use TypeRocket\Console\Commands\InspectTaxonomy;
use TypeRocket\Console\WordPressReport;
use TypeRocket\Core\Container;
use TypeRocket\Http\RouteTemplateCollection;
use TypeRocket\Register\PostType;
use TypeRocket\Register\Registry;
use TypeRocket\Register\Taxonomy;
use TypeRocket\Services\TemplateRouter;
use WP_Query;

class TemplateInspectionTest extends TestCase
{
    public function testReportsRegistrationSourcesAndTemplateOverrides(): void
    {
        $postType = 'tr_inspect_book';
        $taxonomy = 'tr_inspect_topic';
        $termId = null;
        $originalQuery = $GLOBALS['wp_query'];
        $originalPost = $GLOBALS['post'] ?? null;
        $hookNames = ['archive_template', 'single_template', 'single_template_hierarchy', 'taxonomy_template', 'taxonomy_template_hierarchy', 'category_template', 'tag_template', 'template_include', 'typerocket_include_route_template', 'typerocket_after_routes'];
        $originalHooks = [];
        foreach ($hookNames as $hook) {
            $originalHooks[$hook] = isset($GLOBALS['wp_filter'][$hook]) ? clone $GLOBALS['wp_filter'][$hook] : null;
        }

        $list = new ReflectionProperty(Container::class, 'list');
        $alias = new ReflectionProperty(Container::class, 'alias');
        $originalList = $list->getValue();
        $originalAliases = $alias->getValue();
        $list->setValue(null, array_diff_key($originalList, [TemplateRouter::class => true]));
        $alias->setValue(null, array_diff_key($originalAliases, [TemplateRouter::ALIAS => true]));

        try {
            $handler = static function (): never {
                throw new \RuntimeException('Inspecting a template must not call its handler.');
            };
            $book = new PostType('Book', 'Books', ['rewrite' => false], $postType);
            $book->setTemplates(['archive' => __FILE__])->setTemplateRoutes($handler)->register();

            $topic = new Taxonomy('Topic', 'Topics', ['rewrite' => false], $taxonomy);
            register_taxonomy($taxonomy, [$postType], ['rewrite' => false]);
            $topic->addPostType($book)->setTemplates(['archive' => __FILE__]);
            $topic->enableTemplateBypassRouting(['archive' => $handler])->register();

            $postCommand = new InspectPostType();
            $taxonomyCommand = new InspectTaxonomy();
            $postReport = $this->inspect($postCommand, $postType);
            $taxonomyReport = $this->inspect($taxonomyCommand, $taxonomy);
            $this->assertSame('typerocket', $postReport['registration']['registered_by']);
            $this->assertSame('registered', $postReport['typerocket']['registration']);
            $this->assertSame('other', $taxonomyReport['registration']['registered_by']);
            $this->assertSame('extended', $taxonomyReport['typerocket']['registration']);
            $this->assertSame('file_and_route_configured', $postReport['template_overrides']['status']);
            $this->assertSame([], $postReport['template_overrides']['registered_routes']);

            $term = wp_insert_term('Design', $taxonomy, ['slug' => 'design']);
            $this->assertIsArray($term);
            $termId = $term['term_id'];
            $GLOBALS['wp_query'] = new WP_Query(['taxonomy' => $taxonomy, 'term' => 'design']);
            $this->assertTrue(is_tax($taxonomy));
            $this->assertSame(__FILE__, get_taxonomy_template());

            $router = new TemplateRouter(new RouteTemplateCollection());
            Container::singleton(TemplateRouter::class, static fn () => $router, TemplateRouter::ALIAS);
            $router->loadRoutes();
            $book->setTemplateRoutes($handler);
            $topic->enableTemplateBypassRouting(['archive' => $handler]);
            $this->assertSame('route-template.php', basename(get_taxonomy_template()));

            $postTemplates = $this->inspect($postCommand, $postType)['template_overrides'];
            $taxonomyTemplates = $this->inspect($taxonomyCommand, $taxonomy)['template_overrides'];
            $this->assertSame('explicit', $postTemplates['routing_mode']);
            $this->assertSame('convention', $taxonomyTemplates['routing_mode']);
            $this->assertSame(['archive' => __FILE__], $postTemplates['files']);
            $this->assertSame(['archive' => __FILE__], $taxonomyTemplates['files']);
            $this->assertSame(['single-' . $postType . '.php' => 'Closure'], $postTemplates['registered_routes']);
            $this->assertSame(['taxonomy-' . $taxonomy . '.php' => 'Closure'], $taxonomyTemplates['registered_routes']);

            $sources = array_column($this->inspect($postCommand), 'registered_by', 'post_type');
            $this->assertSame('wordpress_core', $sources['post']);
            $this->assertSame('typerocket', $sources[$postType]);

            $topic->enableTemplateBypassRouting(['archive' => null]);
            $taxonomyTemplates = $this->inspect($taxonomyCommand, $taxonomy)['template_overrides'];
            $this->assertSame(['archive' => null], $taxonomyTemplates['configured_handlers']);
            $this->assertSame([], $taxonomyTemplates['registered_routes']);
            $this->assertSame(__FILE__, get_taxonomy_template());
        } finally {
            $GLOBALS['wp_query'] = $originalQuery;
            $GLOBALS['post'] = $originalPost;
            foreach ($originalHooks as $hook => $original) {
                if ($original === null) {
                    unset($GLOBALS['wp_filter'][$hook]);
                } else {
                    $GLOBALS['wp_filter'][$hook] = $original;
                }
            }
            if ($termId !== null) {
                wp_delete_term($termId, $taxonomy);
            }
            unregister_taxonomy($taxonomy);
            unregister_post_type($postType);
            unset(Registry::$postTypes[$postType], Registry::$taxonomies[$taxonomy]);
            $list->setValue(null, $originalList);
            $alias->setValue(null, $originalAliases);
        }
    }

    private function inspect(WordPressReport $report, ?string $id = null): array
    {
        $output = new BufferedOutput();
        $report->write($output, 'json', $id);

        return json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
    }
}
