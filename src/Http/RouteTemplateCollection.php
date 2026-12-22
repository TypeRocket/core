<?php
namespace TypeRocket\Http;

class RouteTemplateCollection
{
    protected const ROUTE_TEMPLATE = __DIR__ . '/temp/route-template.php';

    protected $active = [];
    protected $slugs = [];
    protected $force = false;
    protected $templates = [];
    protected $found;
    protected $selectedSlug;
    /** @var RouteTemplate[]  */
    protected $routes = [];
    protected $hierarchy = [];

    /**
     * Only Allow Route Templates
     *
     * @param bool $force
     */
    public function forceRouteTemplates($force = true)
    {
        $this->force = $force;
    }

    /**
     * Add Route
     *
     * Types include: index, 404, archive, author, category, tag, taxonomy, date,
     * embed, home, frontpage, privacypolicy, page, paged, search, single,
     * singular, attachment
     *
     * @param RouteTemplate $route
     *
     * @return $this
     */
    public function addRoute($route)
    {
        $this->routes[] = $route;

        return $this;
    }

    /**
     * Remove a registered route by instance, retaining other routes for the same slug.
     *
     * @param RouteTemplate $route The route to remove.
     * @return void
     */
    public function removeRoute(RouteTemplate $route): void
    {
        $this->routes = array_filter($this->routes, static fn ($registered) => $registered !== $route);
    }

    /**
     * @return $this
     */
    public function compileRouteHierarchy()
    {
        $this->hierarchy = [];
        $this->slugs = [];

        foreach ($this->routes as $route) {
            $slug = $route->slug();
            $this->hierarchy[$route->type()][] = $slug;
            $this->slugs[$slug] = $route;
        }

        return $this;
    }

    /**
     * @param $template
     *
     * @return mixed
     */
    public function runFoundTemplate($template)
    {
        $slug = $this->selectedSlug ?? $this->found;
        $this->selectedSlug = null;

        /** @var null|RouteTemplate $route */
        $route = $this->slugs[$slug] ?? null;
        if($route && !isset($this->active[$slug])) {
            $this->active[$slug] = true;

            try {
                $route->respond();
            } finally {
                unset($this->active[$slug]);
            }

            if(!defined('TYPEROCKET_ROUTE_TEMPLATE')) {
                define('TYPEROCKET_ROUTE_TEMPLATE', $slug);
            }
        }

        return $template;
    }

    /**
     * Preserve the selected route while later template filters perform their own lookups.
     *
     * @param mixed $template The template path entering WordPress's inclusion filter.
     * @return mixed
     */
    public function rememberSelectedTemplate($template)
    {
        $this->selectedSlug = $template === self::ROUTE_TEMPLATE ? $this->found : null;

        return $template;
    }

    /**
     * @param $templates
     *
     * @return array|mixed
     */
    public function blockTemplates($templates)
    {
        $this->templates = $templates;

        return $this->force ? [] : $templates;
    }

    /**
     * @param $current
     * @param $type
     *
     * @return string
     */
    public function process($current, $type)
    {
        $templates = $this->hierarchy[$type] ?? [];
        // WordPress supplies the filtered hierarchy as its third argument. In force mode it was emptied above.
        $candidates = $this->force ? $this->templates : (func_get_args()[2] ?? $this->templates);

        foreach ($candidates as $temp) {
            // The error renderer can ask for the same template while its route is still running.
            if(!isset($this->active[$temp]) && in_array($temp, $templates)) {
                $this->found = $temp;

                return self::ROUTE_TEMPLATE;
            }
        }

        return $current;
    }

    /**
     * Detect Template
     *
     * @link https://developer.wordpress.org/themes/basics/template-hierarchy/#filter-hierarchy
     */
    public function detectTemplateRoute()
    {
        $previous = $this->hierarchy;
        $this->compileRouteHierarchy();

        foreach (array_diff_key($previous, $this->hierarchy) as $type => $options) {
            remove_filter("{$type}_template_hierarchy", [$this, 'blockTemplates']);
            remove_filter("{$type}_template", [$this, 'process']);
        }

        foreach ($this->hierarchy as $type => $options) {
            add_filter( "{$type}_template_hierarchy", [$this, 'blockTemplates'] );
            add_filter( "{$type}_template", [$this, 'process'], 10, 3);
        }

        if($this->hierarchy) {
            add_filter('template_include', [$this, 'rememberSelectedTemplate'], PHP_INT_MIN);
            add_action('typerocket_include_route_template', [$this, 'runFoundTemplate']);
        } else {
            remove_filter('template_include', [$this, 'rememberSelectedTemplate'], PHP_INT_MIN);
            remove_action('typerocket_include_route_template', [$this, 'runFoundTemplate']);
        }
    }
}
