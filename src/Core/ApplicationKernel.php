<?php
namespace TypeRocket\Core
{

    use TypeRocket\Database\Connection;
    use TypeRocket\Database\Connectors\DatabaseConnector;
    use TypeRocket\Database\Connectors\WordPressCoreDatabaseConnector;
    use TypeRocket\Models\AuthUser;
    use TypeRocket\Models\WPUser;
    use TypeRocket\Utility\RuntimeCache;

    class ApplicationKernel
    {
        protected $loaded = false;

        /**
         * Init Application
         */
        public static function init()
        {
            $app = new static;
            $app->boot();

            if (defined('WPINC')) {
                $app->default();
            }
            elseif(!defined('TYPEROCKET_GALAXY')) {
                $app->root();
            }
            else {
                $app->galaxy();
            }
        }

        /**
         * Boot for default setup
         */
        public function default()
        {
            (new System)->boot();
        }

        /**
         * Boot for root install
         */
        public function root()
        {
            if(!defined('TYPEROCKET_ROOT_INSTALL'))
                define('TYPEROCKET_ROOT_INSTALL', true);

            $this->bootSystemAfterMustUseLoaded();
        }

        /**
         * Boot for Galaxy CLI
         */
        public function galaxy()
        {
            $this->bootSystemAfterMustUseLoaded();
        }

        /**
         * Boot after MU plugins loaded
         */
        public function bootSystemAfterMustUseLoaded()
        {
            static::addFilter('muplugins_loaded', function() {
                if( is_file(TYPEROCKET_ALT_PATH . '/rooter.php') ) {
                    require(TYPEROCKET_ALT_PATH . '/rooter.php');
                }

                (new System)->boot();
                (new Rooter)->boot();
            }, 0, 0);
        }

        /**
         * Boot Container
         */
        public function boot()
        {
            if($this->loaded) {
                return $this;
            }

            $this->loaded = true;

            Container::singleton(Config::class, function() {
                return new Config(TYPEROCKET_CORE_CONFIG_PATH);
            }, Config::ALIAS);

            Container::singleton(RuntimeCache::class, function() {
                return new RuntimeCache();
            }, RuntimeCache::ALIAS);

            Container::singleton(Connection::class, function() {
                return Connection::initDefault();
            }, Connection::ALIAS);

            Container::singleton(AuthUser::class, function() {
                $user_class = \TypeRocket\Utility\Helper::appNamespace('Models\User');
                /** @var WPUser $user */
                $user = (new $user_class);

                try {
                    $wp_user = wp_get_current_user();
                } catch (\Throwable) {
                    throw new \Exception('AuthUser class is not accessible until `plugins_loaded` action has fired');
                }
                $user->wpUser($wp_user);

                return $user;
            }, AuthUser::ALIAS);

            return $this;
        }

        /**
         * @param string $tag
         * @param callable $function
         * @param int $priority
         * @param int $accepted_args
         */
        public static function addFilter(string $tag, callable $function, $priority = 10, $accepted_args = 1)
        {
            if(function_exists('add_filter')) {
                add_filter(...func_get_args());
            } else {
                $GLOBALS['wp_filter'][$tag][$priority]['callbacks'] = ['function' => $function, 'accepted_args' => $accepted_args];
            }
        }

        /**
         * Auto loader
         *
         * Array keys include: `init`, `map`, `prefix`, and `folder`
         *
         * @param array $map
         * @param bool $prepend If true, will prepend the autoloader on the autoload stack
         */
        public static function autoloadPsr4(array &$map = [], $prepend = false)
        {
            if (isset($map['init'])) {
                foreach ($map['init'] as $file) {
                    require $file;
                }
            }
            spl_autoload_register(function ($class) use (&$map) {
                if (isset($map['map'][$class])) {
                    require $map['map'][$class];
                    return;
                }
                $prefix = $map['prefix'];
                $folder = $map['folder'];
                $len = strlen($prefix);
                if (strncmp($prefix, $class, $len) !== 0) {
                    return;
                }
                $file = $folder . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, $len)) . '.php';
                if (is_file($file)) {
                    require $file;
                    return;
                }
            }, true, $prepend);
        }
    }
}

namespace
{
    use TypeRocket\Core\ApplicationKernel;
    use TypeRocket\Http\RouteTemplate;
    use TypeRocket\Http\Template;

    /**
     * Get Constant Variable
     *
     * @param string $name the constant variable name
     * @param null|mixed $default The default value
     * @param bool $env Try getting env data
     *
     * @return mixed
     */
    function typerocket_env($name, $default = null, $env = false) {
        return \TypeRocket\Core\Config::env($name, $default, $env);
    }

    /**
     * Auto loader
     *
     * Array keys include: `init`, `map`, `prefix`, and `folder`
     *
     * @param array $map
     * @param bool $prepend If true, will prepend the autoloader on the autoload stack
     */
    function typerocket_autoload_psr4(array &$map = [], $prepend = false)
    {
        ApplicationKernel::autoloadPsr4(...func_get_args());
    }

    // Older Pro packages load these helper names through Composer before the application boots.
    if(!function_exists('tr_route_template')) {
        /**
         * Create a route for a name in WordPress's template hierarchy.
         *
         * @return RouteTemplate
         */
        function tr_route_template()
        {
            return new RouteTemplate();
        }
    }

    if(!function_exists('tr_template_router')) {
        /**
         * Run a controller from an existing WordPress template, or return its template dispatcher.
         *
         * @param callable|array|string|null $handler Controller action or callback.
         * @param array $args Arguments for the handler method.
         * @param array $construct Arguments for the controller constructor.
         * @param array $middleware Middleware classes or groups.
         * @return Template|null
         */
        function tr_template_router($handler = null, $args = [], $construct = [], $middleware = [])
        {
            if($handler) {
                Template::respond($handler, $args, $construct, $middleware);
                return null;
            }

            return new Template();
        }
    }

    /** @return array{x: int, y: int} Percentages from the left and top of the image. */
    function tr_focal_point(int $attachmentId): array
    {
        return \TypeRocket\Extensions\MediaFocalPoint::get($attachmentId);
    }

    /** CSS object-position or background-position for an attachment. */
    function tr_object_position(int $attachmentId): string
    {
        $point = tr_focal_point($attachmentId);
        return $point['x'] . '% ' . $point['y'] . '%';
    }

    /**
     * Register a Data Grid CSV context on typerocket_loaded.
     *
     * @param string $name Unique context name.
     * @param 'post'|'user'|'term'|'comment'|'option'|'model' $type WordPress or custom-table resource type.
     * @param array{fields: list<string>, post_type?: string, taxonomy?: string, capability?: string, model?: class-string<\TypeRocket\Models\Model>} $settings
     *        Top-level field keys, optional post type or taxonomy, options capability, or custom model class.
     * @return void
     * @throws \InvalidArgumentException If the context is invalid or conflicts with a registered context.
     */
    function tr_data_grid_csv_context(string $name, string $type, array $settings): void
    {
        \TypeRocket\Utility\DataGridCsvContext::add($name, $type, $settings);
    }
}
