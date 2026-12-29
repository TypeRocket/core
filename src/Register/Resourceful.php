<?php
namespace TypeRocket\Register;

use ReflectionClass;
use TypeRocket\Services\TemplateRouter;
use TypeRocket\Utility\Helper;
use TypeRocket\Utility\Sanitize;

trait Resourceful
{
    protected $templates = null;
    protected $resource = null;
    protected ?array $templateRoutingOverrides = null;
    protected array $registeredTemplateRoutes = [];

    /**
     * Route the resource's public templates to its controller by convention.
     *
     * @param array $overrides Optional handlers keyed by action. A null handler leaves the template to WordPress.
     * @return $this
     */
    public function enableTemplateBypassRouting(array $overrides = [])
    {
        $this->templateRoutingOverrides = $overrides;
        $this->refreshTemplateRoutes();

        return $this;
    }

    /**
     * Read the template routing configuration without resolving or registering handlers.
     * @param array $explicit The handlers supplied for explicit template routing.
     * @return array{mode: string, handlers: array, routes: array<string, \TypeRocket\Http\RouteTemplate>}
     */
    protected function templateRoutingConfiguration(array $explicit): array
    {
        $convention = $this->templateRoutingOverrides !== null;

        return [
            'mode' => $convention ? 'convention' : ($explicit ? 'explicit' : 'none'),
            'handlers' => $this->templateRoutingOverrides ?? $explicit,
            'routes' => $this->registeredTemplateRoutes,
        ];
    }

    /**
     * Find public controller actions for the requested templates.
     *
     * @param string[] $actions The actions this resource supports.
     * @return array Handlers keyed by action.
     */
    protected function getTemplateControllerHandlers(array $actions): array
    {
        $resource = $this->getResource('singular');
        $controller = Helper::controllerClass($resource . '_template', false);
        if(!class_exists($controller)) {
            $controller = $this->getResource('controller') ?? Helper::controllerClass($resource, false);
        }

        $class = is_string($controller) && class_exists($controller) ? new ReflectionClass($controller) : null;
        $handlers = $this->templateRoutingOverrides ?? [];

        if($class && $class->isInstantiable()) {
            foreach ($actions as $action) {
                if(!array_key_exists($action, $handlers) && $class->hasMethod($action) && $class->getMethod($action)->isPublic()) {
                    $handlers[$action] = [$controller, $action];
                }
            }
        }

        return $handlers;
    }

    /**
     * Apply the route handlers owned by this registrable resource.
     *
     * @param array $handlers Handlers keyed by WordPress template name.
     * @return void
     */
    protected function applyTemplateRoutes(array $handlers): void
    {
        if(($handlers || $this->registeredTemplateRoutes)
            && ($router = TemplateRouter::getFromContainer()) instanceof TemplateRouter) {
            $this->registeredTemplateRoutes = $router->replaceResourceRoutes($this->registeredTemplateRoutes, $handlers);
        }
    }

    /**
     * Set the Registrable ID for WordPress to use. Don't use reserved names.
     *
     * @param string $id set the ID
     * @param boolean $resource update the resource binding
     * @param int $max
     *
     * @return $this
     */
    public function setId($id, $resource = false)
    {
        $this->setRawId(Sanitize::underscore($id), $resource);

        return $this;
    }

    /**
     * Set the Registrable ID for WordPress to use. Don't use reserved names.
     *
     * @param string $id set the ID in raw form
     * @param boolean $resource update the resource binding
     *
     * @return $this
     */
    public function setRawId($id, $resource = false)
    {
        $length = $this->getMaxIdLength();
        $sub = substr($id, 0, $length);

        $this->id = $sub ?: $id;

        if($resource) {
            $this->resource['singular'] = $this->id;
        }

        return $this;
    }

    /**
     * Override Default Controller and Model
     *
     * @param string $controller_class
     * @return $this
     */
    public function setHandler($controller_class)
    {
        $this->resource['controller'] = $controller_class;

        return $this;
    }

    /**
     * Set Templates
     *
     * @param array $templates
     * @return $this
     */
    public function setTemplates($templates)
    {
        $this->templates = $templates;

        return $this;
    }

    /**
     * Get Templates
     *
     * @return null
     */
    public function getTemplates()
    {
        return $this->templates;
    }

    /**
     * @param string $name options: controller, singular, plural, model, obj
     *
     * @return null
     */
    public function getResource($name)
    {
        return $this->resource[$name] ?? null;
    }
}
