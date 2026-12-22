/**
 * Konfigurasi ESLint untuk frontend ERP Akreditasi.
 *
 * Repositori ini adalah kode JS/JSX murni (tanpa TypeScript), jadi `typecheck`
 * memang tidak berlaku — gate frontend comprised dari lint + `npm run build`.
 *
 * Tingkat aturan sengaja dijaga pada "correctness" (bukan style): Aturan
 * gaya/style tidak diaktifkan karena codebase lama belum pernah di-lint dan
 * memperbaikinya massal di luar lingkup rilis. Aturan yang aktif adalah yang
 * menangkap cacat nyata (undefined variable, hook yang salah, JSX rusak).
 */
module.exports = {
  root: true,
  env: {
    browser: true,
    es2021: true,
    node: true,
  },
  parserOptions: {
    ecmaVersion: 2021,
    sourceType: "module",
    ecmaFeatures: { jsx: true },
  },
  plugins: ["react", "react-hooks"],
  extends: ["eslint:recommended", "plugin:react/recommended"],
  settings: {
    react: { version: "17.0" },
  },
  rules: {
    // JSX transform baru (React 17 automatic runtime) — import React tidak wajib.
    "react/react-in-jsx-scope": "off",
    // Proptypes belum jadi konvensi di codebase ini.
    "react/prop-types": "off",
    // Aturan dari plugin react yang hanya soal gaya penulisan.
    "react/no-unescaped-entities": "off",
    "react/no-unknown-property": "error",
    // Hook: aturan mistakes yang bisa merusak state di produksi.
    "react-hooks/rules-of-hooks": "error",
    "react-hooks/exhaustive-deps": "warn",
    // Variabel tak terpakai: warning, bukan error — cleaning massal di luar
    // lingkup rilis.
    "no-unused-vars": [
      "warn",
      { args: "none", varsIgnorePattern: "^_", ignoreRestSiblings: true },
    ],
    "no-console": "off",
  },
  ignorePatterns: [
    "dist/",
    "build/",
    "node_modules/",
    "public/",
    "coverage/",
    "*.config.js",
    "*.config.cjs",
  ],
};
