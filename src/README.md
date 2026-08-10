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

- React 19, TypeScript, Vite (see `package.json` for exact versions)
- `App.tsx` is the whole UI, `api.ts` the REST client, `types.ts` the shapes the
  REST API returns, `styles.css` the admin styling
- Typecheck without building: `npx tsc --noEmit`
