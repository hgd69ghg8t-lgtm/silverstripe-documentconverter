module.exports = {
  extends: '@silverstripe/eslint-config',
  settings: {
    react: {
      version: '18'
    }
  },
  rules: {
    // These are provided by silverstripe/admin at runtime, see "externals" in @silverstripe/webpack-config
    'import/no-unresolved': ['error', { ignore: ['^jquery$', '^react$', '^lib/Injector$'] }]
  }
};
