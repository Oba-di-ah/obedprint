// Local development default (XAMPP): the frontend and the PHP API are served by the same Apache on localhost,
// so the API lives at a same-origin path. Production builds REPLACE this file (see scripts/build.mjs and README).
window.OBEDPRINT_CONFIG = {
  apiBase: "/obedprint/backend/public/api"
};
