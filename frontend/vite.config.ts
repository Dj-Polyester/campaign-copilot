import { defineConfig } from 'vite'

// The studio compiles its HTML templates in the browser, so include Vue's template compiler.
export default defineConfig({
  resolve: { alias: { vue: 'vue/dist/vue.esm-bundler.js' } },
  build: {
    license: { fileName: 'licenses.txt' },
    rollupOptions: {
      // Keep the two public asset URLs stable for the PHP router.
      output: { entryFileNames: 'app.js', assetFileNames: asset => asset.names.some(name => name.endsWith('.css')) ? 'style.css' : '[name][extname]' }
    }
  }
})
