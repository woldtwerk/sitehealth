// The transform module of the test compiler. Like a framework compiler it
// produces different code for the browser and the server and returns CSS of
// its own, but it needs no package besides esbuild: it appends a marker
// export and leaves the TSX to esbuild's loader.

export const version = 'test-1'

export const filter = /\.testc\.tsx$/

export const jsxImportSource = 'asset-pipeline-test-jsx'

// Bundled into both passes instead of kept external.
export const bundle = ['asset-pipeline-test-bundled']

export function transform(code, { ssr }) {
  return {
    code: `${code}\nexport const side = ${JSON.stringify(ssr ? 'server-side' : 'browser-side')};\n`,
    loader: 'tsx',
    css: '.testc-injected{color:red}',
  }
}
