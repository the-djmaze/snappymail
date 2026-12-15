import commonjs from '@rollup/plugin-commonjs'
import replace from '@rollup/plugin-replace'
import resolve from '@rollup/plugin-node-resolve'
import babel from '@rollup/plugin-babel'

export default {
  input: 'src/turndown.js',
  output: {
    file: 'dist/turndown.snappymail.js',
    format: 'iife',
    name: 'TurndownService'
  },
  external: ['@mixmark-io/domino'],
  plugins: [
    commonjs(),
    replace({ 'process.browser': JSON.stringify(true), preventAssignment: true }),
    resolve(),
    babel({
      babelHelpers: 'bundled',
      plugins: [
//        '@babel/plugin-transform-block-scoping',
//        '@babel/plugin-transform-shorthand-properties'
      ]
    })
  ]
};
