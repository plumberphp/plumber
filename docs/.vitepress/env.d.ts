// Side-effect stylesheet imports (fonts, plugins, the theme's own CSS). TypeScript 6 checks that every side-effect
// import resolves (noUncheckedSideEffectImports); Vite resolves these, so declare them.
declare module '*.css'
