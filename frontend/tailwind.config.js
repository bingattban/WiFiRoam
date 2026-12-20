/** @type {import('tailwindcss').Config} */
export default {
  content: ['./index.html', './src/**/*.{vue,js,ts,jsx,tsx}'],
  theme: {
    extend: {
      colors: {
        wr: {
          primary: '#0f766e',
          'primary-hover': '#115e59',
          'primary-soft': '#f0fdfa',
          ink: '#0f172a',
          canvas: '#f8fafc',
          surface: '#ffffff',
          border: '#e2e8f0',
        },
      },
      fontFamily: {
        sans: ['"IBM Plex Sans Arabic"', 'Inter', 'system-ui', '-apple-system', 'sans-serif'],
        mono: ['"JetBrains Mono"', 'ui-monospace', 'SFMono-Regular', 'Menlo', 'monospace'],
      },
    },
  },
  plugins: [],
};
