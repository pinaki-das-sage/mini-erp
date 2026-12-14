'use strict';
const { defineConfig } = require('@playwright/test');
module.exports = defineConfig({ testDir: '.', testMatch: 'purchasing-defects.spec.js', workers: 1, use: { baseURL: 'http://purchasing.test', browserName: 'chromium' } });
