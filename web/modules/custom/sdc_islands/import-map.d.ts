// Types of sdc_islands' import map specifiers for type checks that do not use
// this module's tsconfig paths, such as the project-wide `tsc -p tsconfig.json`
// (the root tsconfig is scaffolded and not tracked here). Where a tsconfig maps
// the specifier through `paths`, the real file is found first and these
// declarations are not used.

declare module '@sdc-islands/directives' {
  export const onIdle: typeof import('./js/directives').onIdle
  export const onVisible: typeof import('./js/directives').onVisible
}

declare module '@sdc-islands/canvas-swr' {
  const useSWR: typeof import('./modules/sdc_islands_preact/node_modules/swr').default
  export default useSWR
}
