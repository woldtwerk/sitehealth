// Only for the tests (vp test). tsconfig.json extends the project's root
// tsconfig, which this checkout does not have; the tests need no type options.
export default {
  oxc: { tsconfig: false },
}
