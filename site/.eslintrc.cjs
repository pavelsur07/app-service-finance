/* eslint-env node */
const fs = require('fs');
const path = require('path');

const modulesDir = path.resolve(__dirname, 'assets/react/modules');
// Новая папка в modules/ попадает под правило сама.
const moduleZones = fs.readdirSync(modulesDir, { withFileTypes: true })
  .filter((entry) => entry.isDirectory())
  .map(({ name }) => ({
    target: path.join(modulesDir, name),
    from: modulesDir,
    except: [`./${name}`],
    message: 'Модуль не импортирует другой модуль. Общее вынесите в shared/.',
  }));

module.exports = {
  root: true,
  parser: '@typescript-eslint/parser',
  parserOptions: {
    ecmaVersion: 2022,
    sourceType: 'module',
    ecmaFeatures: { jsx: true },
  },
  plugins: ['import', 'react-hooks'],
  settings: {
    'import/resolver': {
      typescript: {
        project: path.resolve(__dirname, 'tsconfig.json'),
      },
    },
  },
  rules: {
    // Граница карантина — главное правило этого PR
    'import/no-restricted-paths': ['error', {
      zones: [
        // Никто кроме entrypoints не импортирует из _legacy/
        {
          target: path.resolve(__dirname, 'assets/react/modules'),
          from: path.resolve(__dirname, 'assets/react/_legacy'),
          message: 'Не импортировать из _legacy/. Перенесите нужное в modules/ или shared/ как часть миграции.',
        },
        {
          target: path.resolve(__dirname, 'assets/react/ui-kit'),
          from: path.resolve(__dirname, 'assets/react/_legacy'),
          message: 'UI Kit не зависит от _legacy/. Никогда.',
        },
        {
          target: path.resolve(__dirname, 'assets/react/shared'),
          from: path.resolve(__dirname, 'assets/react/_legacy'),
          message: 'shared/ не зависит от _legacy/. Если нужна утилита из legacy — перепишите её в shared/ заново.',
        },
        // modules/ изолированы друг от друга, shared/ и ui-kit/ о них не знают
        ...moduleZones,
        {
          target: path.resolve(__dirname, 'assets/react/shared'),
          from: modulesDir,
          message: 'shared/ не зависит от modules/.',
        },
        {
          target: path.resolve(__dirname, 'assets/react/ui-kit'),
          from: modulesDir,
          message: 'UI Kit не зависит от modules/.',
        },
        // _legacy/ не питается новым кодом
        {
          target: path.resolve(__dirname, 'assets/react/_legacy'),
          from: path.resolve(__dirname, 'assets/react/modules'),
          message: '_legacy/ заморожен. Не добавляйте импорты из modules/ в legacy-код.',
        },
        {
          target: path.resolve(__dirname, 'assets/react/_legacy'),
          from: path.resolve(__dirname, 'assets/react/ui-kit'),
          message: '_legacy/ заморожен. Не добавляйте импорты из ui-kit/ в legacy-код.',
        },
      ],
    }],
  },
  overrides: [
    {
      // Включая _legacy/: нарушений там нет, а ошибка хука ломает экран.
      files: ['assets/react/**/*.{ts,tsx}'],
      rules: {
        'react-hooks/rules-of-hooks': 'error',
        'react-hooks/exhaustive-deps': 'error',
      },
    },
    {
      // _legacy/ заморожен и правил не выполняет — цель его удалить, а не чинить.
      files: ['assets/react/**/*.{ts,tsx}', 'assets/api/**/*.{ts,tsx}'],
      excludedFiles: ['assets/react/_legacy/**'],
      // Селекторы вместо @typescript-eslint/eslint-plugin: он не установлен, парсера достаточно.
      rules: {
        'no-restricted-syntax': ['error',
          { selector: 'TSAnyKeyword', message: 'any запрещён: опишите тип или возьмите unknown и сузьте его.' },
          { selector: 'TSNonNullExpression', message: 'Non-null «!» запрещён: сузьте тип проверкой.' },
          {
            selector: "MemberExpression[object.name=/^(window|globalThis|self)$/][property.name='fetch']",
            message: 'Запросы — через apiFetch из @/api/client.',
          },
        ],
        'no-restricted-globals': ['error', { name: 'fetch', message: 'Запросы — через apiFetch из @/api/client.' }],
        'no-warning-comments': ['error', { terms: ['@ts-ignore', '@ts-nocheck', '@ts-expect-error'], location: 'anywhere' }],
      },
    },
  ],
  ignorePatterns: [
    'node_modules/',
    'public/build/',
    'vendor/',
    '*.config.js',
    '*.config.mjs',
    '*.config.cjs',
  ],
};
