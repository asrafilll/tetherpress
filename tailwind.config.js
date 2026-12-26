/**
 * Tailwind for the CordWP admin app.
 * Preflight is off and every rule is scoped under #cordwp-root so nothing leaks into wp-admin.
 * Tokens come from design/tetherpress.lembar (variables at the top of the file).
 */
module.exports = {
	content: [ './src-ui/**/*.js' ],
	important: '#cordwp-root',
	corePlugins: { preflight: false },
	theme: {
		extend: {
			colors: {
				'cordwp-bg': '#F6F7F9',
				line: '#E6E8EC',
				'line-soft': '#F0F1F3',
				ink: '#14161A',
				ink2: '#5B6170',
				// Design value #8A909C, darkened to pass WCAG AA (4.5:1) on every background used.
				ink3: '#666E7D',
				accent: {
					DEFAULT: '#3858E9',
					ink: '#2145E6',
					soft: '#EEF1FD',
					hover: '#2F4FD8',
				},
				violet: '#7B61FF',
				chip: '#F1F2F4',
				border: '#DCDCDE',
				text: '#1E1E1E',
				muted: '#50575E',
				subtle: '#757575',
				't-blue': '#EEF2FF',
				't-green': '#E8F6EE',
				't-red': '#FDEDED',
				't-amber': '#FFF4E0',
				't-violet': '#F2EEFF',
				green: { ink: '#1A7F37', dot: '#1A9F4B' },
				amber: {
					ink: '#9A6100',
					bar: '#E0A030',
					line: '#F2D49B',
					strong: '#F0C33C',
				},
				red: {
					ink: '#C62828',
					bad: '#CC1818',
					soft: '#FCF0F1',
					line: '#F0B8B8',
				},
				purple: { ink: '#6E4BD8' },
				warn: { DEFAULT: '#996800', soft: '#FCF9E8' },
				diff: {
					del: '#9B1C1C',
					add: '#14532D',
					delbg: '#FFF7F7',
					addbg: '#F5FBF6',
					head: '#F6F7F7',
				},
				toast: '#14161A',
			},
			fontFamily: {
				sans: [
					'Inter',
					'system-ui',
					'-apple-system',
					'Segoe UI',
					'Roboto',
					'sans-serif',
				],
				display: [
					'"Plus Jakarta Sans"',
					'Inter',
					'system-ui',
					'sans-serif',
				],
				mono: [
					'"JetBrains Mono"',
					'ui-monospace',
					'SFMono-Regular',
					'Menlo',
					'monospace',
				],
			},
			fontSize: {
				// Line heights follow the design: "normal" (≈1.21) unless a text sets its own.
				11: [ '11px', '13px' ],
				12: [ '12px', '15px' ],
				13: [ '13px', '16px' ],
				14: [ '14px', '17px' ],
				15: [ '15px', '18px' ],
				16: [ '16px', '19px' ],
				17: [ '17px', '21px' ],
				18: [ '18px', '22px' ],
				20: [ '20px', '24px' ],
				22: [ '22px', '27px' ],
				24: [ '24px', '29px' ],
				26: [ '26px', '31px' ],
			},
			boxShadow: {
				card: '0 1px 3px rgba(20, 22, 26, 0.05)',
				raised: '0 2px 8px rgba(20, 22, 26, 0.06)',
				modal: '0 12px 32px rgba(0, 0, 0, 0.15)',
				toast: '0 8px 24px rgba(0, 0, 0, 0.2)',
				pop: '0 8px 24px rgba(20, 22, 26, 0.12)',
			},
			keyframes: {
				'cordwp-fade-in': { from: { opacity: 0 }, to: { opacity: 1 } },
				'cordwp-pop-in': {
					from: {
						opacity: 0,
						transform: 'translate(-50%, -48%) scale(0.97)',
					},
					to: {
						opacity: 1,
						transform: 'translate(-50%, -50%) scale(1)',
					},
				},
				'cordwp-drop': {
					from: { opacity: 0, transform: 'translateY(-4px)' },
					to: { opacity: 1, transform: 'translateY(0)' },
				},
				'cordwp-pulse': {
					'0%, 100%': { opacity: 1 },
					'50%': { opacity: 0.55 },
				},
			},
			animation: {
				'fade-in': 'cordwp-fade-in 150ms ease-out',
				'pop-in': 'cordwp-pop-in 180ms cubic-bezier(0.16, 1, 0.3, 1)',
				drop: 'cordwp-drop 140ms ease-out',
				skeleton: 'cordwp-pulse 1.4s ease-in-out infinite',
			},
		},
	},
	plugins: [],
};
