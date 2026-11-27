<?php

/**
 * @file
 * Hooks of the import map polyfill; core MR !16912 defines the same hook.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alter the aggregated import map.
 *
 * The map aggregates the 'importmap' of the libraries of core, the enabled
 * modules and the active theme chain, and is emitted on every HTML page. Use
 * this hook to change entries of other extensions, or to resolve a conflict:
 * the merge keeps the first definition (core, then modules by machine name,
 * then themes) and logs the others unless the conflict is unset here.
 *
 * The altered map is cached under the 'library_info' tag, so implementations
 * must be static, like hook_library_info_alter(). Changing or removing an
 * entry also changes what is preloaded; an entry added here has no providing
 * library and is never preloaded.
 *
 * @param array $import_map
 *   The keys 'imports', 'scopes' and 'integrity'. Entries under 'imports' and
 *   'scopes' are keyed by module specifier and hold 'data' (path or URL),
 *   'external' (TRUE for URLs used as they are), 'version' and 'cache'.
 *   Entries under 'integrity' are keyed by path or URL and additionally hold
 *   'integrity'.
 * @param array $conflicts
 *   The same top-level keys. Each conflict is keyed by specifier or path and
 *   lists the competing definitions keyed by library, e.g. 'module/library';
 *   the first is the one in $import_map. Unset a conflict once resolved.
 */
function hook_importmap_alter(array &$import_map, array &$conflicts): void {
  if (isset($conflicts['imports']['react']['react/react'])) {
    $import_map['imports']['react'] = $conflicts['imports']['react']['react/react'];
    unset($conflicts['imports']['react']);
  }
}

/**
 * @} End of "addtogroup hooks".
 */
