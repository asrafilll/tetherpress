import { __ } from '@wordpress/i18n';

/** Brand colours for app dots and logos, from the design. */
export const APP_COLORS = {
	claude: '#D97757',
	'claude-code': '#D97757',
	chatgpt: '#10A37F',
	codex: '#14161A',
	cursor: '#14161A',
	gemini: '#4285F4',
	vscode: '#007ACC',
	zed: '#084CCF',
	windsurf: '#0B9A8D',
	other: '#5B6170',
};

export function appColor( key ) {
	return APP_COLORS[ key ] || APP_COLORS.other;
}

export function initial( name ) {
	return ( String( name || '?' ).trim()[ 0 ] || '?' ).toUpperCase();
}

/** What each app is, for the "Connect an AI" grid. */
export function clientInfo() {
	return {
		claude: {
			subtitle: __( 'Desktop, web and mobile', 'cordwp' ),
			lead: __(
				'Works in Claude on the web, the desktop app and your phone. About a minute.',
				'cordwp'
			),
			host: 'claude.ai',
		},
		chatgpt: {
			subtitle: __( 'Plus, Pro and Business plans', 'cordwp' ),
			lead: __(
				'Works in ChatGPT on the web and the desktop app. Takes a few minutes.',
				'cordwp'
			),
			host: 'chatgpt.com',
		},
		gemini: {
			subtitle: __( 'Gemini CLI', 'cordwp' ),
			lead: __( 'Works in Gemini CLI on your computer.', 'cordwp' ),
			host: '',
		},
		cursor: {
			subtitle: __( 'Code editor', 'cordwp' ),
			lead: __( 'Works in Cursor’s chat and agent.', 'cordwp' ),
			host: 'cursor.com',
		},
		vscode: {
			subtitle: __( 'With GitHub Copilot', 'cordwp' ),
			lead: __(
				'Works in VS Code with GitHub Copilot’s agent mode.',
				'cordwp'
			),
			host: 'vscode.dev',
		},
		codex: {
			subtitle: __( 'OpenAI’s coding agent', 'cordwp' ),
			lead: __( 'Works in Codex on your computer.', 'cordwp' ),
			host: '',
		},
		'claude-code': {
			subtitle: __( 'Terminal', 'cordwp' ),
			lead: __( 'Works in Claude Code in your terminal.', 'cordwp' ),
			host: '',
		},
		other: {
			subtitle: __( 'Any app that supports MCP', 'cordwp' ),
			lead: __(
				'For apps that don’t sign in with a browser yet.',
				'cordwp'
			),
			host: '',
		},
	};
}
