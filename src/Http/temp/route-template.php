<?php
/**
 * Dispatch the route only when this is the template selected for inclusion.
 */
defined('ABSPATH') or exit;

do_action('typerocket_include_route_template', __FILE__);
