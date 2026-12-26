<?php
/**
 * The sign-in page an AI app opens: Allow, Done, Paused, No rights and Error states.
 * Matches the "Sign-in · Allow v2" screen and the Sign-in state row in the design file (design/ in the repository).
 *
 * No external fonts, scripts or CDNs. The styles are a registered style handle with
 * wp_add_inline_style(), printed in the head with wp_print_styles(); text is escaped.
 *
 * @package CordWP
 */

declare(strict_types=1);

namespace CordWP\OAuth;

use WP_REST_Response;

final class ConsentPage {

	private const ICONS = array(
		'link'    => '<path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 1 1 0 10h-2"/><line x1="8" x2="16" y1="12" y2="12"/>',
		'file'    => '<path d="M12.5 22H18a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v9.5"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M13.4 15.6a1 1 0 1 0-3-3l-5 5a2 2 0 0 0-.5.9l-.8 2.8a.5.5 0 0 0 .6.6l2.9-.8a2 2 0 0 0 .8-.5z"/>',
		'sliders' => '<line x1="21" x2="14" y1="4" y2="4"/><line x1="10" x2="3" y1="4" y2="4"/><line x1="21" x2="12" y1="12" y2="12"/><line x1="8" x2="3" y1="12" y2="12"/><line x1="21" x2="16" y1="20" y2="20"/><line x1="12" x2="3" y1="20" y2="20"/><line x1="14" x2="14" y1="2" y2="6"/><line x1="8" x2="8" y1="10" y2="14"/><line x1="16" x2="16" y1="18" y2="22"/>',
		'undo'    => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/>',
		'check'   => '<path d="M20 6 9 17l-5-5"/>',
		'pause'   => '<rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/>',
		'lock'    => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
		'alert'   => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
	);

	/** Known app colours for the letter avatar; anything else gets a colour from its name. */
	private const APP_COLORS = array(
		'claude'  => '#D97757',
		'chatgpt' => '#10A37F',
		'openai'  => '#10A37F',
		'cursor'  => '#1E1E1E',
		'visual'  => '#007ACC',
		'vs code' => '#007ACC',
		'gemini'  => '#4285F4',
		'codex'   => '#1E1E1E',
	);

	/**
	 * @param array{app:string, user:string, role:string, action:string, fields:array<string,string>, nonce_field:string, nonce:string} $a
	 */
	public static function allow( array $a ): WP_REST_Response {
		$app  = $a['app'];
		$site = self::site_name();

		$fields = '';
		foreach ( $a['fields'] as $name => $value ) {
			$fields .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		$fields .= '<input type="hidden" name="' . esc_attr( $a['nonce_field'] ) . '" value="' . esc_attr( $a['nonce'] ) . '">';

		$items = array(
			array( 'file', 'blue', __( 'Read and change posts, pages and media', 'cordwp' ) ),
			array( 'sliders', 'amber', __( 'Change everyday settings and run plugin tools', 'cordwp' ) ),
			array( 'undo', 'green', __( 'Changes are saved first, and most can be undone', 'cordwp' ) ),
		);
		$list  = '';
		foreach ( $items as $item ) {
			$list .= '<li><span class="ic ic-' . esc_attr( $item[1] ) . '">' . self::icon( $item[0], 15 ) . '</span>' . esc_html( $item[2] ) . '</li>';
		}

		$body = '<main class="card">'
			. '<div class="conn">' . self::avatar( $app, self::app_color( $app ) ) . '<span class="dots"><i></i><i></i><i></i><span class="link">' . self::icon( 'link', 14 ) . '</span><i></i><i></i><i></i></span>' . self::site_avatar() . '</div>'
			. '<div class="head"><h1>'
			/* translators: 1: app name, 2: site name. */
			. esc_html( sprintf( __( '%1$s wants to work on %2$s', 'cordwp' ), $app, $site ) ) . '</h1>'
			/* translators: 1: user display name, 2: role name. */
			. '<p class="muted">' . esc_html( sprintf( __( 'Signed in as %1$s · %2$s', 'cordwp' ), $a['user'], $a['role'] ) ) . '</p></div>'
			. '<ul class="cando">' . $list . '</ul>'
			. '<form method="post" action="' . esc_url( $a['action'] ) . '" class="buttons">' . $fields
			. '<button type="submit" name="decision" value="cancel" class="btn">' . esc_html__( 'Cancel', 'cordwp' ) . '</button>'
			. '<button type="submit" name="decision" value="allow" class="btn primary">' . esc_html__( 'Allow', 'cordwp' ) . '</button>'
			. '</form>'
			/* translators: %s: app name. */
			. '<p class="note">' . esc_html( sprintf( __( '%s acts as you, with your rights. Disconnect it any time in CordWP.', 'cordwp' ), $app ) ) . '</p>'
			. '</main>';

		/* translators: %s: app name. */
		return self::page( sprintf( __( 'Connect %s', 'cordwp' ), $app ), $body );
	}

	/** Shown after Allow when the app opens through its own scheme (cursor://, vscode://). */
	public static function done( string $app, string $redirect ): WP_REST_Response {
		$scheme = strtolower( (string) wp_parse_url( $redirect, PHP_URL_SCHEME ) );
		$url    = esc_url( $redirect, array_merge( wp_allowed_protocols(), array( $scheme ) ) );
		$body   = self::state_card(
			'check',
			'ok',
			/* translators: %s: app name. */
			sprintf( __( '%s is connected', 'cordwp' ), $app ),
			/* translators: %s: app name. */
			sprintf( __( 'You can close this tab and go back to %s.', 'cordwp' ), $app ),
			/* translators: %s: app name. */
			'<a class="quiet" href="' . $url . '">' . esc_html( sprintf( __( 'Didn’t open? Open %s', 'cordwp' ), $app ) ) . '</a>'
		);
		$head = '<meta http-equiv="refresh" content="0;url=' . $url . '">';
		/* translators: %s: app name. */
		return self::page( sprintf( __( '%s is connected', 'cordwp' ), $app ), $body, 200, $head );
	}

	public static function paused(): WP_REST_Response {
		$button = '<a class="btn" href="' . esc_url( admin_url( 'admin.php?page=cordwp' ) ) . '">' . esc_html__( 'Open CordWP', 'cordwp' ) . '</a>';
		$body   = self::state_card(
			'pause',
			'grey',
			__( 'AI access is paused on this site', 'cordwp' ),
			__( 'An administrator paused AI access. Turn it back on in CordWP › Home, then try connecting again.', 'cordwp' ),
			$button
		);
		return self::page( __( 'AI access is paused', 'cordwp' ), $body, 403 );
	}

	public static function no_rights( string $user, string $role, string $needed_role, string $switch_url ): WP_REST_Response {
		$button = '<a class="btn" href="' . esc_url( $switch_url ) . '">' . esc_html__( 'Sign in as someone else', 'cordwp' ) . '</a>';
		$body   = self::state_card(
			'lock',
			'warn',
			__( 'Your account can’t connect AI apps', 'cordwp' ),
			/* translators: 1: user name, 2: their role, 3: role needed. */
			sprintf( __( 'You’re signed in as %1$s (%2$s). Ask a site administrator to give you the %3$s role, or to connect the app for you.', 'cordwp' ), $user, $role, $needed_role ),
			$button
		);
		return self::page( __( 'Can’t connect', 'cordwp' ), $body, 403 );
	}

	/** A request we cannot verify. Never redirects anywhere. */
	public static function error( string $detail ): WP_REST_Response {
		$body = self::state_card(
			'alert',
			'bad',
			__( 'This sign-in link can’t be used', 'cordwp' ),
			__( 'Go back to the app and try connecting again.', 'cordwp' ),
			'<p class="detail">' . esc_html( $detail ) . '</p>'
		);
		return self::page( __( 'Sign-in problem', 'cordwp' ), $body, 400 );
	}

	private static function state_card( string $icon, string $tone, string $title, string $text, string $extra_html ): string {
		return '<main class="card state">'
			. '<span class="big ic-' . esc_attr( $tone ) . '">' . self::icon( $icon, 22 ) . '</span>'
			. '<h1>' . esc_html( $title ) . '</h1>'
			. '<p class="muted">' . esc_html( $text ) . '</p>'
			. $extra_html
			. '</main>';
	}

	private static function page( string $title, string $body, int $status = 200, string $head_extra = '' ): WP_REST_Response {
		$html = '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
			. '<meta name="referrer" content="no-referrer">'
			. '<title>' . esc_html( $title . ' · ' . self::site_name() ) . '</title>' . $head_extra
			. self::styles() . '</head><body>'
			. $body
			. '<footer><span class="brand">' . self::icon( 'link', 12 ) . '</span>' . esc_html__( 'Secured by CordWP · open source', 'cordwp' ) . '</footer>'
			. '</body></html>';

		$response = new WP_REST_Response( $html, $status );
		$response->header( 'Content-Type', 'text/html; charset=utf-8' );
		$response->header( 'X-CordWP-Html', '1' );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-Frame-Options', 'DENY' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src https: http: data:; frame-ancestors 'none'; base-uri 'none'" );
		return $response;
	}

	/** The page's styles, through the WordPress styles API (no hand-written style tag). */
	private static function styles(): string {
		$styles = wp_styles();
		wp_deregister_style( 'cordwp-consent' );
		$styles->done = array_values( array_diff( $styles->done, array( 'cordwp-consent' ) ) );
		wp_register_style( 'cordwp-consent', false, array(), CORDWP_VERSION );
		wp_add_inline_style( 'cordwp-consent', self::css() );
		ob_start();
		wp_print_styles( array( 'cordwp-consent' ) );
		return (string) ob_get_clean();
	}

	private static function site_name(): string {
		$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		return '' !== trim( $name ) ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private static function site_avatar(): string {
		$icon = get_site_icon_url( 112 );
		if ( $icon ) {
			return '<img class="av" src="' . esc_url( $icon ) . '" alt="" width="56" height="56">';
		}
		return self::avatar( self::site_name(), '#6B3E26' );
	}

	private static function avatar( string $name, string $color ): string {
		$letter = function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( trim( $name ), 0, 1 ) ) : strtoupper( substr( trim( $name ), 0, 1 ) );
		return '<span class="av" style="background:' . esc_attr( $color ) . '" aria-hidden="true">' . esc_html( '' !== $letter ? $letter : '?' ) . '</span>';
	}

	private static function app_color( string $app ): string {
		$lower = strtolower( $app );
		foreach ( self::APP_COLORS as $needle => $color ) {
			if ( str_contains( $lower, $needle ) ) {
				return $color;
			}
		}
		$palette = array( '#3858E9', '#7B61FF', '#0E7C66', '#B4530A', '#B42D6B', '#2C3338' );
		return $palette[ abs( crc32( $lower ) ) % count( $palette ) ];
	}

	private static function icon( string $name, int $size ): string {
		return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . self::ICONS[ $name ] . '</svg>';
	}

	private static function css(): string {
		return 'html{-webkit-text-size-adjust:100%}*{box-sizing:border-box}'
			. 'body{margin:0;min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:24px;padding:24px 16px;'
			. 'font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,"Helvetica Neue",Arial,sans-serif;color:#14161A;'
			. 'background:#F6F7F9;background-image:linear-gradient(200deg,#F4F6FF 0%,#F7F2FF 60%,#F6F7F9 100%)}'
			. '.card{width:100%;max-width:460px;background:#fff;border:1px solid #E6E8EC;border-radius:18px;box-shadow:0 16px 48px rgba(42,47,138,.12);padding:36px;display:flex;flex-direction:column;gap:24px}'
			. '@media (max-width:480px){.card{padding:24px}}'
			. '.conn{display:flex;align-items:center;justify-content:center;gap:12px}'
			. '.av{width:56px;height:56px;border-radius:16px;display:inline-flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:24px;object-fit:cover;flex:none}'
			. '.dots{display:inline-flex;align-items:center;gap:4px}.dots i{width:5px;height:5px;border-radius:50%;background:#C5CBE0;display:block}'
			. '.link{width:28px;height:28px;border-radius:14px;background:#EEF2FF;color:#3858E9;display:inline-flex;align-items:center;justify-content:center}'
			. '.head{text-align:center;display:flex;flex-direction:column;gap:6px}'
			. 'h1{margin:0;font-size:21px;line-height:1.3;font-weight:700;text-align:center;overflow-wrap:anywhere;text-wrap:balance}'
			. '.muted{margin:0;color:#8A909C;font-size:13px;text-align:center;overflow-wrap:anywhere}'
			. '.cando{list-style:none;margin:0;padding:16px;background:#F6F7F9;border-radius:12px;display:flex;flex-direction:column;gap:12px}'
			. '.cando li{display:flex;align-items:center;gap:12px;font-weight:500}'
			. '.ic{width:30px;height:30px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;flex:none}'
			. '.ic-blue{background:#EEF2FF;color:#3858E9}.ic-amber{background:#FFF4E0;color:#9A6100}.ic-green{background:#E8F6EE;color:#1A7F37}'
			. '.buttons{display:flex;gap:12px;margin:0}'
			. '.btn{flex:1;display:inline-flex;align-items:center;justify-content:center;min-height:40px;padding:10px 18px;border-radius:8px;border:1px solid #DCDCDE;background:#fff;color:#1E1E1E;font:inherit;font-weight:500;text-decoration:none;cursor:pointer}'
			. '.btn:hover{background:#F6F7F9}.btn:focus-visible{outline:2px solid #3858E9;outline-offset:2px}'
			. '.btn.primary{background:#3858E9;border-color:#3858E9;color:#fff;font-size:15px;font-weight:600}.btn.primary:hover{background:#2145E6}'
			. '.note{margin:0;color:#8A909C;font-size:12px;text-align:center}'
			. '.state{align-items:center;text-align:center;gap:16px}.state .btn{flex:none}'
			. '.big{width:48px;height:48px;border-radius:14px;display:inline-flex;align-items:center;justify-content:center}'
			. '.ic-ok{background:#EDFAEF;color:#008A20}.ic-grey{background:#F0F0F1;color:#50575E}.ic-warn{background:#FCF9E8;color:#996800}.ic-bad{background:#FCF0F1;color:#CC1818}'
			. '.state .muted{font-size:14px;color:#50575E}.detail{margin:0;font-size:12px;color:#8A909C}'
			. '.quiet{color:#3858E9;font-size:13px}'
			. 'footer{display:flex;align-items:center;gap:8px;color:#8A909C;font-size:12px;font-weight:500}'
			. '.brand{width:20px;height:20px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;color:#fff;background:linear-gradient(225deg,#3858E9,#7B61FF)}'
			. '@media (prefers-reduced-motion:no-preference){.btn{transition:background-color .15s}}';
	}
}
