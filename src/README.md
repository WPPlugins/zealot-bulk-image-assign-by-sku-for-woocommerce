# Source for the admin app

`assets/app/wpz-pis.js` and `assets/app/wpz-pis.css` are built from the files in
this folder. They are committed to the plugin because a WordPress install has no
build step, so the source that produced them ships alongside them.

## Build

```
npm install
npm run build
```

Vite writes the result to `../assets/app/`. Nothing else in the plugin is
generated: every PHP file is the source.

- TypeScript, Vite (see `package.json` for exact versions)
- React is not bundled: the app runs on WordPress's own copy (`wp-element`),
  so `react` and `react-dom` are build externals and `wp-jsx-runtime.ts`
  provides the JSX runtime on top of it (WordPress only ships one from 6.6)
- `App.tsx` is the whole UI, `api.ts` the REST client, `types.ts` the shapes the
  REST API returns, `styles.css` the admin styling
- Typecheck without building: `npx tsc --noEmit`
