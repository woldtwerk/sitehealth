<?php
// phpcs:ignoreFile

/**
 * @file
 * Local development settings.
 */

 /**
 * Salt for one-time login links, cancel links, form tokens, etc.
 */
$settings['hash_salt'] = '45d43d7b726f3b4e185f7c625490b795';

/**
 * Configure stage_file_proxy.
 */
$config['stage_file_proxy.settings']['origin'] = '';

/**
 * Enable local development services.
 */
$settings['container_yamls'][] = DRUPAL_ROOT . '/sites/development.services.yml';

/**
 * CSP
 */
$config['csp.settings']['enforce']['directives']['script-src-elem']['base'] = 'any';
$config['csp.settings']['enforce']['directives']['style-src-elem']['base'] = 'any';
$config['csp.settings']['enforce']['directives']['connect-src']['base'] = 'any';
$config['csp.settings']['enforce']['directives']['font-src']['base'] = 'any';
