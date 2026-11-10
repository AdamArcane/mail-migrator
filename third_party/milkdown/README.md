# Milkdown Crepe

The bundled editor, stylesheet, and license notices live in
`public/vendor/milkdown-crepe` and are served by Laravel's existing web server.
To rebuild them, run `npm ci && npm run build` from this directory with Node.js
and npm. The app uses the generated assets directly, so regular development and
deployment only need the existing Laravel runtime.
