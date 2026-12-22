<?php
/**
 * Plugin Name:       MCP Switch
 * Description:       Interruttore per l'accesso MCP. OFF di default: application password sospese e route REST MCP bloccate (403). ON temporaneo con spegnimento automatico.
 * Version:           1.2.1
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Plugin URI:        https://github.com/virtualwayofme/mcp-switch
 * License:           GPL-2.0-or-later
 *
 * Installazione: copia questo file in wp-content/mu-plugins/mcp-switch.php
 * (crea la cartella mu-plugins se non esiste). Non serve attivarlo.
 *
 * Come funziona
 * - OFF (default): il filtro wp_is_application_passwords_available restituisce false,
 *   quindi nessuna richiesta REST/XML-RPC si autentica con application password.
 *   Le password esistenti restano nel database: sono sospese, non cancellate.
 *   In più, le route REST che iniziano con /mcp o /elementor/mcp ricevono 403 (protezione aggiuntiva).
 * - ON: entrambe le protezioni si disattivano fino al timestamp salvato in
 *   mcp_switch_enabled_until. La scadenza si verifica a ogni richiesta confrontando
 *   quel timestamp con time(): nessun wp-cron.
 *
 * Emergenza: define( 'MCP_SWITCH_FORCE_OFF', true ); in wp-config.php forza OFF
 * qualunque cosa dica l'interruttore.
 *
 * Route aggiuntive da bloccare: filtro 'mcp_switch_blocked_route_prefixes'
 * (array di prefissi, es. [ '/mcp', '/elementor/mcp', '/altro/prefisso' ]).
 *
 * Plugin MCP: mentre è OFF, i plugin con "MCP" nel nome (e chi li richiede) non
 * vengono caricati fuori dall'admin. Restano attivi nel database e ripartono da soli
 * quando MCP è ON. Scelta modificabile in Impostazioni → MCP Switch.
 *
 * Aggiornamenti: due volte al giorno (wp-cron) il plugin controlla l'ultima release
 * su GitHub, verifica la firma Ed25519 del file e, se è valida e la versione è più
 * recente, sostituisce questo file. Senza firma valida non installa nulla.
 * define( 'MCP_SWITCH_DISABLE_UPDATES', true ); in wp-config.php li disattiva.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MCP_Switch {

	const OPT_UNTIL        = 'mcp_switch_enabled_until';
	const OPT_DURATION     = 'mcp_switch_duration_hours';
	const OPT_LOG          = 'mcp_switch_log';
	const DEFAULT_HOURS    = 3;
	const MIN_HOURS        = 1;
	const MAX_HOURS        = 24; // Durata massima di una singola attivazione.
	const MAX_WINDOW_HOURS = 24; // Tempo residuo massimo dopo una o più proroghe.
	const LOG_SIZE         = 20;
	const CAP              = 'manage_options';
	const NONCE            = 'mcp_switch';
	const PAGE             = 'mcp-switch';
	const REST_NS          = 'mcp-switch/v1';
	const VERSION          = '1.2.1'; // Deve coincidere con "Version:" nell'intestazione.
	const ACTIONS          = array( 'on', 'extend', 'off', 'save', 'check', 'save_updates', 'save_plugins' );

	public static function init(): void {
		// Blocco principale: application password.
		add_filter( 'wp_is_application_passwords_available', array( __CLASS__, 'filter_app_passwords' ), PHP_INT_MAX );
		add_filter( 'wp_is_application_passwords_available_for_user', array( __CLASS__, 'filter_app_passwords' ), PHP_INT_MAX );

		// Protezione aggiuntiva: 403 sulle route MCP. Priorità massima per avere l'ultima parola.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'block_mcp_routes' ), PHP_INT_MAX, 3 );

		// Niente cache (LiteSpeed incluso) per le risposte MCP e per lo stato.
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'nocache_headers' ), PHP_INT_MAX, 3 );

		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_post_mcp_switch', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_query_args' ) );

		MCP_Switch_Updater::init();
		MCP_Switch_Plugins::init();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			self::register_cli();
		}
	}

	/* ------------------------------------------------------------------
	 * Stato
	 * ------------------------------------------------------------------ */

	public static function forced_off(): bool {
		return defined( 'MCP_SWITCH_FORCE_OFF' ) && MCP_SWITCH_FORCE_OFF;
	}

	public static function enabled_until(): int {
		return max( 0, (int) get_option( self::OPT_UNTIL, 0 ) );
	}

	/**
	 * Confronto con il timestamp a ogni chiamata. Alla scadenza non si scrive nulla
	 * nel database: lo stato OFF si ricava dal timestamp passato, così non ci sono
	 * race condition con un'attivazione contemporanea.
	 */
	public static function is_on(): bool {
		if ( self::forced_off() ) {
			return false;
		}
		return self::enabled_until() > time();
	}

	public static function remaining(): int {
		return self::is_on() ? self::enabled_until() - time() : 0;
	}

	public static function duration_hours(): int {
		$hours = (int) get_option( self::OPT_DURATION, self::DEFAULT_HOURS );
		return min( self::MAX_HOURS, max( self::MIN_HOURS, $hours ) );
	}

	public static function status(): array {
		$on = self::is_on();
		return array(
			'on'                => $on,
			'forced_off'        => self::forced_off(),
			'enabled_until'     => $on ? self::enabled_until() : 0,
			'remaining_seconds' => self::remaining(),
			'duration_hours'    => self::duration_hours(),
			'now'               => time(),
		);
	}

	/* ------------------------------------------------------------------
	 * Comandi
	 * ------------------------------------------------------------------ */

	public static function turn_on(): bool {
		if ( self::forced_off() ) {
			return false;
		}
		$until = time() + self::duration_hours() * HOUR_IN_SECONDS;
		update_option( self::OPT_UNTIL, $until, true );
		self::log( 'on', $until );
		return true;
	}

	/** Aggiunge la durata alla scadenza attuale (o ad adesso, se è OFF). */
	public static function extend(): bool {
		if ( self::forced_off() ) {
			return false;
		}
		$now   = time();
		$base  = max( $now, self::enabled_until() );
		$until = min( $base + self::duration_hours() * HOUR_IN_SECONDS, $now + self::MAX_WINDOW_HOURS * HOUR_IN_SECONDS );
		update_option( self::OPT_UNTIL, $until, true );
		self::log( 'extend', $until );
		return true;
	}

	public static function turn_off(): void {
		update_option( self::OPT_UNTIL, 0, true );
		self::log( 'off', 0 );
	}

	public static function set_duration( int $hours ): int {
		$hours = min( self::MAX_HOURS, max( self::MIN_HOURS, $hours ) );
		update_option( self::OPT_DURATION, $hours, true );
		self::log( 'duration', $hours );
		return $hours;
	}

	public static function log( string $event, int|string $value ): void {
		$log = get_option( self::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				't' => time(),
				'u' => get_current_user_id(),
				'e' => $event,
				'v' => $value,
			)
		);
		update_option( self::OPT_LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	/* ------------------------------------------------------------------
	 * Blocchi
	 * ------------------------------------------------------------------ */

	public static function filter_app_passwords( $available ) {
		return self::is_on() ? $available : false;
	}

	public static function block_mcp_routes( $result, $server, $request ) {
		if ( self::is_on() || ! ( $request instanceof WP_REST_Request ) ) {
			return $result;
		}
		if ( ! self::is_mcp_route( $request->get_route() ) ) {
			return $result;
		}
		return new WP_Error(
			'mcp_switch_off',
			'MCP è disattivato su questo sito.',
			array( 'status' => 403 )
		);
	}

	private static function normalize_route( string $route ): string {
		$route = strtolower( rawurldecode( $route ) );
		$route = (string) preg_replace( '#/+#', '/', '/' . $route );
		$route = rtrim( $route, '/' );
		return '' === $route ? '/' : $route;
	}

	public static function blocked_prefixes(): array {
		$prefixes = (array) apply_filters( 'mcp_switch_blocked_route_prefixes', array( '/mcp', '/elementor/mcp' ) );
		$out      = array();
		foreach ( $prefixes as $prefix ) {
			if ( is_string( $prefix ) && '' !== trim( $prefix, '/ ' ) ) {
				$out[] = self::normalize_route( trim( $prefix ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function route_matches( string $route, array $prefixes ): bool {
		$route = self::normalize_route( $route );
		foreach ( $prefixes as $prefix ) {
			if ( $route === $prefix || str_starts_with( $route, $prefix . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function is_mcp_route( string $route ): bool {
		return self::route_matches( $route, self::blocked_prefixes() );
	}

	public static function nocache_headers( $response, $server, $request ) {
		if ( ! ( $request instanceof WP_REST_Request ) ) {
			return $response;
		}
		$route = $request->get_route();
		if ( ! self::is_mcp_route( $route ) && ! self::route_matches( $route, array( '/' . self::REST_NS ) ) ) {
			return $response;
		}
		if ( $response instanceof WP_HTTP_Response ) {
			$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
			$response->header( 'Pragma', 'no-cache' );
			$response->header( 'Expires', 'Wed, 11 Jan 1984 05:00:00 GMT' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		}
		// API ufficiale di LiteSpeed Cache; non fa nulla se il plugin non c'è.
		do_action( 'litespeed_control_set_nocache', 'mcp-switch: risposta MCP o di stato' );
		return $response;
	}

	/* ------------------------------------------------------------------
	 * REST di stato
	 * ------------------------------------------------------------------ */

	public static function register_rest(): void {
		register_rest_route(
			self::REST_NS,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( self::status() ),
				'permission_callback' => static fn() => current_user_can( self::CAP ),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Admin bar
	 * ------------------------------------------------------------------ */

	public static function action_url( string $do ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'mcp_switch',
					'do'     => $do,
				),
				admin_url( 'admin-post.php' )
			),
			self::NONCE . '_' . $do
		);
	}

	public static function settings_url(): string {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	public static function human_remaining( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$h       = intdiv( $seconds, HOUR_IN_SECONDS );
		$m       = (int) ceil( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );
		if ( 60 === $m ) {
			++$h;
			$m = 0;
		}
		return $h > 0 ? sprintf( '%d h %02d min', $h, $m ) : sprintf( '%d min', $m );
	}

	private static function time_label( int $ts ): string {
		return wp_date( 'H:i', $ts ) . ( wp_date( 'Ymd', $ts ) !== wp_date( 'Ymd' ) ? ' (' . wp_date( 'd/m', $ts ) . ')' : '' );
	}

	public static function admin_bar( WP_Admin_Bar $bar ): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$on    = self::is_on();
		$hours = self::duration_hours();
		$label = $on ? 'MCP: ON · ' . self::human_remaining( self::remaining() ) : 'MCP: OFF';

		$bar->add_node(
			array(
				'id'    => 'mcp-switch',
				'title' => '<span class="mcp-switch-dot" aria-hidden="true"></span><span class="mcp-switch-label">' . esc_html( $label ) . '</span>',
				'href'  => self::settings_url(),
				'meta'  => array(
					'class' => $on ? 'mcp-switch-on' : 'mcp-switch-off',
					'title' => $on ? 'Accesso MCP attivo' : 'Accesso MCP disattivato',
				),
			)
		);

		if ( self::forced_off() ) {
			$bar->add_node(
				array(
					'parent' => 'mcp-switch',
					'id'     => 'mcp-switch-forced',
					'title'  => 'Forzato OFF da wp-config.php',
				)
			);
		} elseif ( $on ) {
			$until     = self::enabled_until();
			$new_until = min( $until + $hours * HOUR_IN_SECONDS, time() + self::MAX_WINDOW_HOURS * HOUR_IN_SECONDS );
			$bar->add_node(
				array(
					'parent' => 'mcp-switch',
					'id'     => 'mcp-switch-expiry',
					'title'  => esc_html( 'Scade alle ' . self::time_label( $until ) ),
				)
			);
			$bar->add_node(
				array(
					'parent' => 'mcp-switch',
					'id'     => 'mcp-switch-extend',
					'title'  => esc_html( sprintf( 'Prolunga di %d h (fino alle %s)', $hours, self::time_label( $new_until ) ) ),
					'href'   => self::action_url( 'extend' ),
				)
			);
			$bar->add_node(
				array(
					'parent' => 'mcp-switch',
					'id'     => 'mcp-switch-off',
					'title'  => 'Disattiva ora',
					'href'   => self::action_url( 'off' ),
				)
			);
		} else {
			$bar->add_node(
				array(
					'parent' => 'mcp-switch',
					'id'     => 'mcp-switch-on',
					'title'  => esc_html( sprintf( 'Attiva per %d h', $hours ) ),
					'href'   => self::action_url( 'on' ),
				)
			);
		}

		$bar->add_node(
			array(
				'parent' => 'mcp-switch',
				'id'     => 'mcp-switch-settings',
				'title'  => 'Impostazioni',
				'href'   => self::settings_url(),
			)
		);
	}

	public static function assets(): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( self::CAP ) ) {
			return;
		}

		$css = '#wpadminbar #wp-admin-bar-mcp-switch > .ab-item{display:flex;align-items:center;gap:6px}'
			. '#wpadminbar .mcp-switch-dot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#8c8f94}'
			. '#wpadminbar .mcp-switch-on .mcp-switch-dot{background:#00ba37;box-shadow:0 0 0 2px rgba(0,186,55,.3)}'
			. '#wpadminbar .mcp-switch-on > .ab-item{color:#7ee2a0}'
			. '#wpadminbar .mcp-switch-off .mcp-switch-dot{background:#d63638}';
		wp_add_inline_style( 'admin-bar', $css );

		$cfg = array(
			'statusUrl' => esc_url_raw( rest_url( self::REST_NS . '/status' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'until'     => self::is_on() ? self::enabled_until() : 0,
			'now'       => time(),
		);

		$js = '(function(){'
			. 'var cfg=' . wp_json_encode( $cfg ) . ';'
			. 'var item=document.getElementById("wp-admin-bar-mcp-switch");if(!item)return;'
			. 'var el=item.querySelector(".mcp-switch-label");if(!el)return;'
			. 'var skew=Date.now()/1000-cfg.now,until=cfg.until;'
			. 'function pad(n){return n<10?"0"+n:""+n}'
			. 'function fmt(s){var h=Math.floor(s/3600),m=Math.ceil((s%3600)/60);if(m===60){h++;m=0}return h>0?h+" h "+pad(m)+" min":m+" min"}'
			. 'function render(){var rem=until?Math.round(until-(Date.now()/1000-skew)):0;'
			. 'var on=rem>0;el.textContent=on?"MCP: ON \u00b7 "+fmt(rem):"MCP: OFF";'
			. 'item.classList.toggle("mcp-switch-on",on);item.classList.toggle("mcp-switch-off",!on)}'
			. 'function refresh(){fetch(cfg.statusUrl,{credentials:"same-origin",cache:"no-store",headers:{"X-WP-Nonce":cfg.nonce}})'
			. '.then(function(r){return r.ok?r.json():null}).then(function(d){if(!d)return;skew=Date.now()/1000-d.now;until=d.on?d.enabled_until:0;render()}).catch(function(){})}'
			. 'render();setInterval(render,30000);'
			. 'document.addEventListener("visibilitychange",function(){if(!document.hidden)refresh()});'
			. '})();';
		wp_add_inline_script( 'admin-bar', $js, 'after' );
	}

	/* ------------------------------------------------------------------
	 * Azioni (admin-post) e pagina impostazioni
	 * ------------------------------------------------------------------ */

	public static function handle_action(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Permessi insufficienti.', 403 );
		}
		$do = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		if ( ! in_array( $do, self::ACTIONS, true ) ) {
			wp_die( 'Azione non valida.', 400 );
		}
		check_admin_referer( self::NONCE . '_' . $do );

		$msg = $do;
		switch ( $do ) {
			case 'on':
				$msg = self::turn_on() ? 'on' : 'forced';
				break;
			case 'extend':
				$msg = self::extend() ? 'extend' : 'forced';
				break;
			case 'off':
				self::turn_off();
				break;
			case 'save':
				if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
					wp_die( 'Metodo non consentito.', 405 );
				}
				$hours = isset( $_POST['duration_hours'] ) ? absint( wp_unslash( $_POST['duration_hours'] ) ) : self::DEFAULT_HOURS;
				self::set_duration( $hours );
				break;
			case 'save_updates':
				if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
					wp_die( 'Metodo non consentito.', 405 );
				}
				MCP_Switch_Updater::set_auto( ! empty( $_POST['auto_update'] ) );
				$msg = 'save';
				break;
			case 'save_plugins':
				if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
					wp_die( 'Metodo non consentito.', 405 );
				}
				$checked = isset( $_POST['plugins'] ) && is_array( $_POST['plugins'] )
					? array_map( 'sanitize_text_field', wp_unslash( $_POST['plugins'] ) )
					: array();
				MCP_Switch_Plugins::save( ! empty( $_POST['plugins_enabled'] ), $checked );
				$msg = 'save';
				break;
			case 'check':
				if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
					wp_die( 'Metodo non consentito.', 405 );
				}
				$msg = MCP_Switch_Updater::run( true );
				break;
		}

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = self::settings_url();
		}
		$redirect = add_query_arg( 'mcp_switch_msg', $msg, remove_query_arg( 'mcp_switch_msg', $redirect ) );
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function removable_query_args( array $args ): array {
		$args[] = 'mcp_switch_msg';
		return $args;
	}

	public static function admin_notices(): void {
		if ( empty( $_GET['mcp_switch_msg'] ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		$messages = array(
			'on'     => array( 'success', 'MCP attivato fino alle %s.' ),
			'extend' => array( 'success', 'MCP prolungato fino alle %s.' ),
			'off'    => array( 'info', 'MCP disattivato. Le application password sono sospese.' ),
			'save'   => array( 'success', 'Durata salvata.' ),
			'forced' => array( 'error', 'MCP_SWITCH_FORCE_OFF è attivo in wp-config.php: impossibile attivare.' ),
			'updated'      => array( 'success', 'MCP Switch aggiornato alla versione %v.' ),
			'uptodate'     => array( 'info', 'MCP Switch è già all\'ultima versione (%v).' ),
			'update_error' => array( 'error', 'Aggiornamento non riuscito: %e' ),
		);
		$key = sanitize_key( wp_unslash( $_GET['mcp_switch_msg'] ) );
		if ( ! isset( $messages[ $key ] ) ) {
			return;
		}
		[ $type, $text ] = $messages[ $key ];
		if ( str_contains( $text, '%s' ) ) {
			$text = sprintf( $text, self::is_on() ? self::time_label( self::enabled_until() ) : '—' );
		}
		$update = MCP_Switch_Updater::state();
		$text   = str_replace(
			array( '%v', '%e' ),
			array( (string) ( $update['latest'] ?: self::VERSION ), (string) ( $update['error'] ?: 'errore sconosciuto' ) ),
			$text
		);
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	public static function admin_menu(): void {
		add_options_page( 'MCP Switch', 'MCP Switch', self::CAP, self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	private static function button_form( string $do, string $label, string $class = 'button' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">'
			. '<input type="hidden" name="action" value="mcp_switch">'
			. '<input type="hidden" name="do" value="' . esc_attr( $do ) . '">'
			. wp_nonce_field( self::NONCE . '_' . $do, '_wpnonce', true, false )
			. '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>'
			. '</form>';
	}

	private static function count_app_passwords(): array {
		$user_ids = get_users(
			array(
				'meta_key' => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'   => 'ID',
				'blog_id'  => 0,
			)
		);
		$users = 0;
		$total = 0;
		foreach ( $user_ids as $id ) {
			$n = count( WP_Application_Passwords::get_user_application_passwords( (int) $id ) );
			if ( $n > 0 ) {
				++$users;
				$total += $n;
			}
		}
		return array( $users, $total );
	}

	public static function render_page(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$on    = self::is_on();
		$hours = self::duration_hours();
		[ $ap_users, $ap_total ] = self::count_app_passwords();
		$log    = get_option( self::OPT_LOG, array() );
		$events = array(
			'on'       => 'Attivato',
			'extend'   => 'Prolungato',
			'off'      => 'Disattivato',
			'duration' => 'Durata cambiata',
			'update'   => 'Plugin aggiornato',
			'failsafe' => 'Sospensione plugin disattivata da errore',
		);
		?>
		<div class="wrap">
			<h1>MCP Switch</h1>

			<h2>Stato</h2>
			<?php if ( self::forced_off() ) : ?>
				<p><strong style="color:#d63638">OFF (forzato)</strong> — <code>MCP_SWITCH_FORCE_OFF</code> è definito in wp-config.php.</p>
			<?php elseif ( $on ) : ?>
				<p>
					<strong style="color:#008a20">ON</strong> — scade alle
					<strong><?php echo esc_html( self::time_label( self::enabled_until() ) ); ?></strong>
					(tra <?php echo esc_html( self::human_remaining( self::remaining() ) ); ?>).
				</p>
				<p>
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup costruito ed escapato in button_form().
					echo self::button_form( 'extend', sprintf( 'Prolunga di %d h', $hours ), 'button button-primary' );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo self::button_form( 'off', 'Disattiva ora' );
					?>
				</p>
			<?php else : ?>
				<p><strong style="color:#d63638">OFF</strong> — application password sospese, route MCP bloccate con 403.</p>
				<p>
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo self::button_form( 'on', sprintf( 'Attiva per %d h', $hours ), 'button button-primary' );
					?>
				</p>
			<?php endif; ?>

			<h2>Durata</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mcp_switch">
				<input type="hidden" name="do" value="save">
				<?php wp_nonce_field( self::NONCE . '_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mcp-switch-duration">Durata di attivazione</label></th>
						<td>
							<input type="number" id="mcp-switch-duration" name="duration_hours" class="small-text"
								min="<?php echo (int) self::MIN_HOURS; ?>" max="<?php echo (int) self::MAX_HOURS; ?>" step="1"
								value="<?php echo (int) $hours; ?>"> ore
							<p class="description">
								Vale per "Attiva" e per ogni "Prolunga". Il tempo residuo non supera mai
								<?php echo (int) self::MAX_WINDOW_HOURS; ?> ore.
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Salva durata' ); ?>
			</form>

			<?php MCP_Switch_Plugins::render_section(); ?>

			<?php MCP_Switch_Updater::render_section(); ?>

			<h2>Dettagli</h2>
			<ul style="list-style:disc;padding-left:20px">
				<li>Application password esistenti: <strong><?php echo (int) $ap_total; ?></strong> su <?php echo (int) $ap_users; ?> utenti.
					<?php echo $on ? 'Utilizzabili.' : 'Sospese (non cancellate): tornano valide quando MCP è ON.'; ?></li>
				<li>Prefissi REST bloccati quando è OFF: <code><?php echo implode( '</code>, <code>', array_map( 'esc_html', self::blocked_prefixes() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></code></li>
				<li>Stato via REST (solo amministratori, non in cache): <code><?php echo esc_html( rest_url( self::REST_NS . '/status' ) ); ?></code></li>
				<li>La scadenza si verifica a ogni richiesta: non dipende da wp-cron.</li>
			</ul>

			<h2>Ultimi eventi</h2>
			<?php if ( empty( $log ) || ! is_array( $log ) ) : ?>
				<p>Nessun evento.</p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:760px">
					<thead><tr><th>Quando</th><th>Utente</th><th>Evento</th><th>Dettaglio</th></tr></thead>
					<tbody>
					<?php foreach ( $log as $row ) : ?>
						<?php
						$user   = ! empty( $row['u'] ) ? get_userdata( (int) $row['u'] ) : false;
						$event  = (string) ( $row['e'] ?? '' );
						$raw    = $row['v'] ?? 0;
						$value  = (int) $raw;
						$detail = '';
						if ( in_array( $event, array( 'on', 'extend' ), true ) && $value ) {
							$detail = 'fino alle ' . self::time_label( $value );
						} elseif ( 'duration' === $event ) {
							$detail = $value . ' h';
						} elseif ( in_array( $event, array( 'update', 'failsafe' ), true ) ) {
							$detail = (string) $raw;
						}
						?>
						<tr>
							<td><?php echo esc_html( wp_date( 'd/m/Y H:i', (int) ( $row['t'] ?? 0 ) ) ); ?></td>
							<td><?php echo esc_html( $user ? $user->user_login : 'WP-CLI / sistema' ); ?></td>
							<td><?php echo esc_html( $events[ $event ] ?? $event ); ?></td>
							<td><?php echo esc_html( $detail ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------
	 * WP-CLI: wp mcp-switch status|on|extend|off
	 * ------------------------------------------------------------------ */

	private static function register_cli(): void {
		WP_CLI::add_command(
			'mcp-switch status',
			static function () {
				$s = self::status();
				WP_CLI::line( $s['on'] ? 'ON, scade tra ' . self::human_remaining( $s['remaining_seconds'] ) : ( $s['forced_off'] ? 'OFF (forzato)' : 'OFF' ) );
			}
		);
		WP_CLI::add_command(
			'mcp-switch on',
			static function () {
				self::turn_on() ? WP_CLI::success( 'ON fino alle ' . self::time_label( self::enabled_until() ) ) : WP_CLI::error( 'MCP_SWITCH_FORCE_OFF è attivo.' );
			}
		);
		WP_CLI::add_command(
			'mcp-switch extend',
			static function () {
				self::extend() ? WP_CLI::success( 'ON fino alle ' . self::time_label( self::enabled_until() ) ) : WP_CLI::error( 'MCP_SWITCH_FORCE_OFF è attivo.' );
			}
		);
		WP_CLI::add_command(
			'mcp-switch off',
			static function () {
				self::turn_off();
				WP_CLI::success( 'OFF' );
			}
		);
		WP_CLI::add_command(
			'mcp-switch update',
			static function () {
				$result = MCP_Switch_Updater::run( true );
				$state  = MCP_Switch_Updater::state();
				if ( 'updated' === $result ) {
					WP_CLI::success( 'Aggiornato alla versione ' . $state['latest'] );
				} elseif ( 'uptodate' === $result ) {
					WP_CLI::success( 'Già all\'ultima versione (' . self::VERSION . ')' );
				} else {
					WP_CLI::error( 'Aggiornamento non riuscito: ' . $state['error'] );
				}
			}
		);
	}
}

/**
 * Aggiornamento automatico da GitHub Releases.
 *
 * Ogni release deve avere due allegati: mcp-switch.php e mcp-switch.php.sig
 * (firma Ed25519 del file, in base64). Il file viene installato solo se:
 * la firma è valida per PUBLIC_KEY, la versione è più recente di quella installata,
 * l'intestazione è quella di MCP Switch e il PHP non ha errori di sintassi.
 * La sostituzione è atomica (rename) e la versione precedente resta in mcp-switch.php.bak.
 */
final class MCP_Switch_Updater {

	const REPO        = 'virtualwayofme/mcp-switch';
	const PUBLIC_KEY  = 'FSEAQNeINAHD7yHCGZZIcNOEFni5maz/9N568BnMDwg=';
	const CRON_HOOK   = 'mcp_switch_update_check';
	const OPT_STATE   = 'mcp_switch_update_state';
	const OPT_AUTO    = 'mcp_switch_auto_update';
	const OPT_LOCK    = 'mcp_switch_update_lock';
	const MAX_BYTES   = 1048576;

	public static function init(): void {
		if ( self::disabled() ) {
			return;
		}
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function disabled(): bool {
		return defined( 'MCP_SWITCH_DISABLE_UPDATES' ) && MCP_SWITCH_DISABLE_UPDATES;
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'twicedaily', self::CRON_HOOK );
		}
	}

	public static function auto_enabled(): bool {
		return (bool) get_option( self::OPT_AUTO, true );
	}

	public static function set_auto( bool $enabled ): void {
		update_option( self::OPT_AUTO, $enabled ? 1 : 0, false );
	}

	public static function state(): array {
		$state = get_option( self::OPT_STATE, array() );
		return array_merge(
			array(
				'checked' => 0,
				'latest'  => '',
				'error'   => '',
			),
			is_array( $state ) ? $state : array()
		);
	}

	private static function save_state( array $changes ): void {
		update_option( self::OPT_STATE, array_merge( self::state(), $changes, array( 'checked' => time() ) ), false );
	}

	public static function cron(): void {
		self::run( self::auto_enabled() );
	}

	private static function asset_url( string $name ): string {
		return 'https://github.com/' . self::REPO . '/releases/latest/download/' . $name;
	}

	private static function fetch( string $url ): string|WP_Error {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 5,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'MCP-Switch-Updater/' . MCP_Switch::VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'mcp_switch_http', sprintf( 'HTTP %d da %s', $code, $url ) );
		}
		return (string) wp_remote_retrieve_body( $response );
	}

	public static function parse_version( string $code ): string {
		if ( ! preg_match( '/^[ \t\/*#@]*Plugin Name:\s*MCP Switch\s*$/mi', $code ) ) {
			return '';
		}
		return preg_match( '/^[ \t\/*#@]*Version:\s*([0-9]+\.[0-9]+\.[0-9]+)\s*$/mi', $code, $m ) ? $m[1] : '';
	}

	public static function verify_signature( string $code, string $signature_b64 ): bool {
		$signature = base64_decode( trim( $signature_b64 ), true );
		$key       = base64_decode( self::PUBLIC_KEY, true );
		if ( false === $signature || false === $key || 64 !== strlen( $signature ) || 32 !== strlen( $key ) ) {
			return false;
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached( $signature, $code, $key );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function syntax_ok( string $code ): bool {
		try {
			token_get_all( $code, TOKEN_PARSE );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Controlla GitHub e, se $install è true, installa la nuova versione.
	 *
	 * @return string 'updated' | 'uptodate' | 'available' | 'update_error'
	 */
	public static function run( bool $install ): string {
		if ( self::disabled() ) {
			self::save_state( array( 'error' => 'aggiornamenti disattivati da MCP_SWITCH_DISABLE_UPDATES.' ) );
			return 'update_error';
		}

		$code = self::fetch( self::asset_url( 'mcp-switch.php' ) );
		if ( is_wp_error( $code ) ) {
			self::save_state( array( 'error' => $code->get_error_message() ) );
			return 'update_error';
		}
		$latest = self::parse_version( $code );
		if ( '' === $latest ) {
			self::save_state( array( 'error' => 'il file scaricato non è MCP Switch o non ha una versione valida.' ) );
			return 'update_error';
		}
		if ( ! version_compare( $latest, MCP_Switch::VERSION, '>' ) ) {
			self::save_state(
				array(
					'latest' => $latest,
					'error'  => '',
				)
			);
			return 'uptodate';
		}
		if ( ! $install ) {
			self::save_state(
				array(
					'latest' => $latest,
					'error'  => '',
				)
			);
			return 'available';
		}

		$signature = self::fetch( self::asset_url( 'mcp-switch.php.sig' ) );
		if ( is_wp_error( $signature ) ) {
			self::save_state( array( 'latest' => $latest, 'error' => 'firma non scaricabile: ' . $signature->get_error_message() ) );
			return 'update_error';
		}
		if ( ! self::verify_signature( $code, $signature ) ) {
			self::save_state( array( 'latest' => $latest, 'error' => 'firma non valida: file NON installato.' ) );
			return 'update_error';
		}
		if ( ! self::syntax_ok( $code ) ) {
			self::save_state( array( 'latest' => $latest, 'error' => 'il file scaricato contiene errori di sintassi.' ) );
			return 'update_error';
		}

		$error = self::install( $code );
		if ( '' !== $error ) {
			self::save_state( array( 'latest' => $latest, 'error' => $error ) );
			return 'update_error';
		}

		MCP_Switch::log( 'update', MCP_Switch::VERSION . ' → ' . $latest );
		self::save_state(
			array(
				'latest'    => $latest,
				'error'     => '',
				'installed' => time(),
			)
		);
		return 'updated';
	}

	/** Sostituisce questo file. Restituisce '' se va tutto bene, altrimenti il motivo. */
	private static function install( string $code ): string {
		$file = __FILE__;
		$dir  = dirname( $file );
		if ( ! is_writable( $file ) || ! is_writable( $dir ) ) {
			return 'la cartella ' . basename( $dir ) . ' non è scrivibile da PHP: aggiorna a mano via FTP.';
		}

		// Un solo aggiornamento alla volta (add_option fallisce se il lock esiste già).
		$lock = (int) get_option( self::OPT_LOCK, 0 );
		if ( $lock && $lock > time() - 300 ) {
			return 'un altro aggiornamento è in corso, riprova tra qualche minuto.';
		}
		delete_option( self::OPT_LOCK );
		if ( ! add_option( self::OPT_LOCK, time(), '', false ) ) {
			return 'un altro aggiornamento è in corso, riprova tra qualche minuto.';
		}

		try {
			// Estensioni non .php: mu-plugins carica ogni *.php nella cartella.
			$tmp    = $file . '.tmp';
			$backup = $file . '.bak';
			if ( false === file_put_contents( $tmp, $code, LOCK_EX ) || hash_file( 'sha256', $tmp ) !== hash( 'sha256', $code ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return 'impossibile scrivere il file temporaneo.';
			}
			@chmod( $tmp, fileperms( $file ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@copy( $file, $backup ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( ! rename( $tmp, $file ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return 'impossibile sostituire il file.';
			}
			if ( function_exists( 'opcache_invalidate' ) ) {
				opcache_invalidate( $file, true );
			}
			return '';
		} finally {
			delete_option( self::OPT_LOCK );
		}
	}

	public static function render_section(): void {
		$state  = self::state();
		$latest = $state['latest'];
		?>
		<h2>Aggiornamenti</h2>
		<?php if ( self::disabled() ) : ?>
			<p>Disattivati da <code>MCP_SWITCH_DISABLE_UPDATES</code> in wp-config.php. Versione installata: <strong><?php echo esc_html( MCP_Switch::VERSION ); ?></strong>.</p>
			<?php
			return;
		endif;
		?>
		<p>
			Versione installata: <strong><?php echo esc_html( MCP_Switch::VERSION ); ?></strong>.
			<?php if ( $latest && version_compare( $latest, MCP_Switch::VERSION, '>' ) ) : ?>
				<strong style="color:#996800">Disponibile la <?php echo esc_html( $latest ); ?>.</strong>
			<?php elseif ( $latest ) : ?>
				Ultima su GitHub: <?php echo esc_html( $latest ); ?>.
			<?php endif; ?>
			<?php if ( $state['checked'] ) : ?>
				Ultimo controllo: <?php echo esc_html( wp_date( 'd/m/Y H:i', (int) $state['checked'] ) ); ?>.
			<?php endif; ?>
		</p>
		<?php if ( $state['error'] ) : ?>
			<p style="color:#d63638">Ultimo errore: <?php echo esc_html( $state['error'] ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:8px">
			<input type="hidden" name="action" value="mcp_switch">
			<input type="hidden" name="do" value="save_updates">
			<?php wp_nonce_field( MCP_Switch::NONCE . '_save_updates' ); ?>
			<label>
				<input type="checkbox" name="auto_update" value="1" <?php checked( self::auto_enabled() ); ?>>
				Installa automaticamente le nuove versioni (controllo due volte al giorno da
				<a href="<?php echo esc_url( 'https://github.com/' . self::REPO . '/releases' ); ?>" target="_blank" rel="noopener">GitHub</a>, solo file firmati)
			</label>
			<button type="submit" class="button" style="margin-left:8px">Salva</button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mcp_switch">
			<input type="hidden" name="do" value="check">
			<?php wp_nonce_field( MCP_Switch::NONCE . '_check' ); ?>
			<button type="submit" class="button">Controlla e installa ora</button>
		</form>
		<?php
	}
}

/**
 * Sospensione dei plugin MCP quando lo switch è OFF.
 *
 * I plugin MCP non vengono disattivati nel database: mentre lo switch è OFF
 * semplicemente non vengono caricati (filtro su active_plugins), su tutte le
 * richieste tranne l'area admin e WP-CLI. Così si sospendono e riprendono subito,
 * anche alla scadenza, senza scritture nel database e senza toccare le loro
 * impostazioni. Nell'admin restano caricati, quindi la pagina Plugin mostra lo
 * stato reale e attivare/disattivare plugin funziona normalmente.
 *
 * Quali plugin: nome, cartella o file contengono "MCP" come parola, oppure
 * richiedono (Requires Plugins) un plugin sospeso. Si può correggere la scelta
 * in Impostazioni → MCP Switch.
 *
 * Sicurezza: se una richiesta con plugin sospesi termina con un errore fatale di
 * classe/funzione mancante (un altro plugin dipendeva da un plugin MCP), la
 * sospensione si disattiva da sola e lo segnala nella pagina impostazioni.
 */
final class MCP_Switch_Plugins {

	const OPT_ENABLED  = 'mcp_switch_plugins_enabled';
	const OPT_INCLUDE  = 'mcp_switch_plugins_include';
	const OPT_EXCLUDE  = 'mcp_switch_plugins_exclude';
	const OPT_SCAN     = 'mcp_switch_plugins_scan';
	const OPT_FAILSAFE = 'mcp_switch_plugins_failsafe';
	const TOKEN        = '/(?<![a-z0-9])mcp(?![a-z])/i';

	private static bool $filtering   = false;
	private static ?array $memo_list = null;
	private static ?array $memo_raw  = null;

	public static function init(): void {
		if ( self::should_filter() ) {
			self::$filtering = true;
			add_filter( 'option_active_plugins', array( __CLASS__, 'filter_active' ), PHP_INT_MAX );
			add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'preserve_active' ), PHP_INT_MAX );
			add_filter( 'site_option_active_sitewide_plugins', array( __CLASS__, 'filter_network' ), PHP_INT_MAX );
			add_filter( 'pre_update_site_option_active_sitewide_plugins', array( __CLASS__, 'preserve_network' ), PHP_INT_MAX );
			register_shutdown_function( array( __CLASS__, 'shutdown' ) );
		}

		// Aggiorna l'elenco dei plugin MCP (legge le intestazioni: solo in admin).
		add_action( 'load-plugins.php', array( __CLASS__, 'scan' ) );
		add_action( 'activated_plugin', array( __CLASS__, 'scan' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'scan' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'after_plugin_row', array( __CLASS__, 'notice_row' ), 10, 1 );
		add_action( 'admin_head-plugins.php', array( __CLASS__, 'plugins_css' ) );
	}

	public static function enabled(): bool {
		return (bool) get_option( self::OPT_ENABLED, true ) && ! get_option( self::OPT_FAILSAFE, false );
	}

	private static function should_filter(): bool {
		if ( MCP_Switch::is_on() || ! self::enabled() ) {
			return false;
		}
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		return true;
	}

	/* ---------- Quali plugin ---------- */

	private static function str_list( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	public static function slug( string $basename ): string {
		$dir = dirname( $basename );
		return '.' === $dir ? basename( $basename, '.php' ) : $dir;
	}

	/** Motivo per cui il plugin è sospeso in automatico, oppure ''. */
	public static function auto_reason( string $basename ): string {
		$scan = get_option( self::OPT_SCAN, array() );
		if ( preg_match( self::TOKEN, $basename ) ) {
			return 'cartella o file contiene "MCP"';
		}
		if ( in_array( $basename, self::str_list( $scan['names'] ?? array() ), true ) ) {
			return 'nome contiene "MCP"';
		}
		return '';
	}

	/**
	 * Plugin da sospendere tra quelli indicati, comprese le dipendenze dichiarate.
	 *
	 * @param string[] $basenames Plugin attivi.
	 * @return string[]
	 */
	public static function suspended( array $basenames, bool $overrides = true ): array {
		$include  = $overrides ? self::str_list( get_option( self::OPT_INCLUDE, array() ) ) : array();
		$exclude  = $overrides ? self::str_list( get_option( self::OPT_EXCLUDE, array() ) ) : array();
		$scan     = get_option( self::OPT_SCAN, array() );
		$requires = is_array( $scan['requires'] ?? null ) ? $scan['requires'] : array();

		$out = array();
		foreach ( $basenames as $b ) {
			if ( in_array( $b, $exclude, true ) ) {
				continue;
			}
			if ( in_array( $b, $include, true ) || '' !== self::auto_reason( $b ) ) {
				$out[ $b ] = true;
			}
		}
		// Chi richiede un plugin sospeso viene sospeso anche lui (fino a 5 livelli).
		for ( $i = 0; $i < 5; $i++ ) {
			$slugs   = array_map( array( __CLASS__, 'slug' ), array_keys( $out ) );
			$changed = false;
			foreach ( $basenames as $b ) {
				if ( isset( $out[ $b ] ) || in_array( $b, $exclude, true ) ) {
					continue;
				}
				$deps = self::str_list( $requires[ $b ] ?? array() );
				if ( array_intersect( $deps, $slugs ) ) {
					$out[ $b ] = true;
					$changed   = true;
				}
			}
			if ( ! $changed ) {
				break;
			}
		}
		return array_keys( $out );
	}

	/** Legge le intestazioni dei plugin e salva quali hanno "MCP" nel nome e le dipendenze. */
	public static function scan(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$names    = array();
		$requires = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( preg_match( self::TOKEN, (string) ( $data['Name'] ?? '' ) ) ) {
				$names[] = $file;
			}
			$deps = trim( (string) ( $data['RequiresPlugins'] ?? '' ) );
			if ( '' !== $deps ) {
				$requires[ $file ] = array_values( array_filter( array_map( 'trim', explode( ',', $deps ) ) ) );
			}
		}
		$new = array(
			'names'    => $names,
			'requires' => $requires,
		);
		$old = get_option( self::OPT_SCAN, array() );
		unset( $old['time'] );
		if ( $old !== $new ) {
			update_option( self::OPT_SCAN, $new + array( 'time' => time() ), true );
		}
	}

	/* ---------- Filtri ---------- */

	private static function raw_active(): array {
		remove_filter( 'option_active_plugins', array( __CLASS__, 'filter_active' ), PHP_INT_MAX );
		$raw = get_option( 'active_plugins', array() );
		add_filter( 'option_active_plugins', array( __CLASS__, 'filter_active' ), PHP_INT_MAX );
		return self::str_list( $raw );
	}

	private static function raw_network(): array {
		if ( ! is_multisite() ) {
			return array();
		}
		remove_filter( 'site_option_active_sitewide_plugins', array( __CLASS__, 'filter_network' ), PHP_INT_MAX );
		$raw = get_site_option( 'active_sitewide_plugins', array() );
		add_filter( 'site_option_active_sitewide_plugins', array( __CLASS__, 'filter_network' ), PHP_INT_MAX );
		return is_array( $raw ) ? $raw : array();
	}

	private static function suspended_now(): array {
		$active = self::raw_active();
		$all    = array_merge( $active, array_keys( self::raw_network() ) );
		$key    = array( $all, get_option( self::OPT_INCLUDE ), get_option( self::OPT_EXCLUDE ), get_option( self::OPT_SCAN ) );
		if ( null === self::$memo_list || self::$memo_raw !== $key ) {
			self::$memo_raw  = $key;
			self::$memo_list = self::suspended( array_values( array_unique( $all ) ) );
		}
		return self::$memo_list;
	}

	public static function filter_active( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}
		$hide = self::suspended_now();
		return array_values( array_filter( $plugins, static fn( $p ) => ! in_array( $p, $hide, true ) ) );
	}

	public static function filter_network( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}
		$hide = self::suspended_now();
		return array_filter( $plugins, static fn( $p ) => ! in_array( $p, $hide, true ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Se qualcosa salva active_plugins mentre i plugin MCP sono nascosti (es. un
	 * plugin attivato via REST), rimette nell'elenco quelli nascosti: altrimenti
	 * verrebbero disattivati davvero.
	 */
	public static function preserve_active( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$hidden = array_intersect( self::raw_active(), self::suspended_now() );
		return array_values( array_unique( array_merge( $value, $hidden ) ) );
	}

	public static function preserve_network( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$hide = self::suspended_now();
		foreach ( self::raw_network() as $plugin => $time ) {
			if ( in_array( $plugin, $hide, true ) && ! isset( $value[ $plugin ] ) ) {
				$value[ $plugin ] = $time;
			}
		}
		return $value;
	}

	/** Failsafe: un plugin dipendeva da un plugin MCP sospeso → smetto di sospendere. */
	public static function shutdown(): void {
		$e = error_get_last();
		if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			return;
		}
		if ( ! preg_match( '/not found|undefined (function|method|constant)/i', (string) $e['message'] ) ) {
			return;
		}
		$msg = substr( (string) $e['message'], 0, 300 );
		update_option(
			self::OPT_FAILSAFE,
			array(
				't'   => time(),
				'msg' => $msg,
			),
			true
		);
		MCP_Switch::log( 'failsafe', $msg );
	}

	/* ---------- Admin ---------- */

	private static function show_on_plugins_page( string $file ): bool {
		return current_user_can( MCP_Switch::CAP ) && self::enabled() && in_array( $file, self::suspended_admin_list(), true );
	}

	/** Badge rosso/blu sotto la descrizione del plugin. */
	public static function row_meta( $meta, $file ) {
		if ( ! is_array( $meta ) || ! self::show_on_plugins_page( (string) $file ) ) {
			return $meta;
		}
		$off    = ! MCP_Switch::is_on();
		$meta[] = '<span class="mcp-switch-badge ' . ( $off ? 'is-off' : 'is-on' ) . '">'
			. esc_html( $off ? 'Sospeso da MCP Switch' : 'MCP ON: caricato' ) . '</span>';
		return $meta;
	}

	/** Riga di avviso sotto il plugin, come quelle degli aggiornamenti. */
	public static function notice_row( $file ): void {
		$file = (string) $file;
		if ( ! self::show_on_plugins_page( $file ) ) {
			return;
		}
		$table   = function_exists( '_get_list_table' ) ? _get_list_table( 'WP_Plugins_List_Table' ) : null;
		$colspan = $table ? (int) $table->get_column_count() : 4;
		$off     = ! MCP_Switch::is_on();

		if ( $off ) {
			$class = 'notice-error';
			$text  = '<strong>Sospeso da MCP Switch.</strong> Resta attivo, ma il sito non lo carica finché MCP è OFF.';
			$link  = MCP_Switch::forced_off()
				? ''
				: sprintf(
					' <a href="%s">Attiva MCP per %d h</a> ·',
					esc_url( MCP_Switch::action_url( 'on' ) ),
					MCP_Switch::duration_hours()
				);
		} else {
			$class = 'notice-info';
			$text  = sprintf(
				'<strong>MCP è ON:</strong> questo plugin è caricato. Verrà sospeso alle %s, quando MCP torna OFF.',
				esc_html( wp_date( 'H:i', MCP_Switch::enabled_until() ) )
			);
			$link  = sprintf( ' <a href="%s">Disattiva MCP ora</a> ·', esc_url( MCP_Switch::action_url( 'off' ) ) );
		}
		$link .= sprintf( ' <a href="%s">Impostazioni</a>', esc_url( MCP_Switch::settings_url() . '#mcp-switch-plugins' ) );

		printf(
			'<tr class="plugin-update-tr active mcp-switch-row"><td colspan="%1$d" class="plugin-update colspanchange"><div class="update-message notice inline %2$s notice-alt"><p>%3$s%4$s</p></div></td></tr>',
			$colspan, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- int.
			esc_attr( $class ),
			$text, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- testo fisso, parti variabili escapate sopra.
			$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- URL escapati sopra.
		);
	}

	/** Bordo rosso a sinistra delle righe sospese, al posto di quello blu degli attivi. */
	public static function plugins_css(): void {
		if ( ! current_user_can( MCP_Switch::CAP ) || ! self::enabled() ) {
			return;
		}
		$color     = MCP_Switch::is_on() ? '#72aee6' : '#d63638';
		$selectors = array();
		foreach ( self::suspended_admin_list() as $file ) {
			$attr        = 'tr[data-plugin="' . esc_attr( $file ) . '"]';
			$selectors[] = '.plugins ' . $attr . ' th.check-column';
			$selectors[] = '.plugins ' . $attr . ' + .mcp-switch-row td';
		}
		echo '<style>'
			. '.mcp-switch-badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;font-weight:600;line-height:1.6}'
			. '.mcp-switch-badge.is-off{background:#d63638;color:#fff}'
			. '.mcp-switch-badge.is-on{background:#e5f5fa;color:#0a4b78}'
			. ( $selectors ? implode( ',', $selectors ) . '{border-left:4px solid ' . esc_html( $color ) . ' !important}' : '' )
			. '</style>';
	}

	private static function active_list(): array {
		$active = self::str_list( get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			$active  = array_merge( $active, is_array( $network ) ? array_keys( $network ) : array() );
		}
		return array_values( array_unique( $active ) );
	}

	private static function suspended_admin_list(): array {
		if ( null === self::$memo_list ) {
			self::$memo_list = self::suspended( self::active_list() );
		}
		return self::$memo_list;
	}

	public static function save( bool $enabled, array $checked ): void {
		update_option( self::OPT_ENABLED, $enabled ? 1 : 0, true );
		delete_option( self::OPT_FAILSAFE );

		$include = array();
		$exclude = array();
		$auto_list = self::suspended( self::active_list(), false );
		foreach ( self::active_list() as $b ) {
			$auto = in_array( $b, $auto_list, true );
			$want = in_array( $b, $checked, true );
			if ( $want && ! $auto ) {
				$include[] = $b;
			} elseif ( ! $want && $auto ) {
				$exclude[] = $b;
			}
		}
		update_option( self::OPT_INCLUDE, $include, true );
		update_option( self::OPT_EXCLUDE, $exclude, true );
		self::$memo_list = null;
	}

	public static function render_section(): void {
		self::scan();
		self::$memo_list = null;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all       = get_plugins();
		$active    = self::active_list();
		$suspended = self::suspended_admin_list();
		$include   = self::str_list( get_option( self::OPT_INCLUDE, array() ) );
		$exclude   = self::str_list( get_option( self::OPT_EXCLUDE, array() ) );
		$failsafe  = get_option( self::OPT_FAILSAFE, false );
		$scan      = get_option( self::OPT_SCAN, array() );
		$requires  = is_array( $scan['requires'] ?? null ) ? $scan['requires'] : array();
		usort( $active, static fn( $a, $b ) => ( in_array( $b, $suspended, true ) <=> in_array( $a, $suspended, true ) ) ?: strcasecmp( $a, $b ) );
		?>
		<h2 id="mcp-switch-plugins">Plugin MCP</h2>
		<?php if ( is_array( $failsafe ) ) : ?>
			<div class="notice notice-error inline"><p>
				La sospensione si è disattivata da sola il <?php echo esc_html( wp_date( 'd/m/Y H:i', (int) ( $failsafe['t'] ?? 0 ) ) ); ?>
				perché un plugin dipendeva da un plugin MCP sospeso:<br><code><?php echo esc_html( (string) ( $failsafe['msg'] ?? '' ) ); ?></code><br>
				Togli la spunta al plugin coinvolto (o a chi lo richiede) e salva per riattivarla.
			</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mcp_switch">
			<input type="hidden" name="do" value="save_plugins">
			<?php wp_nonce_field( MCP_Switch::NONCE . '_save_plugins' ); ?>
			<p>
				<label>
					<input type="checkbox" name="plugins_enabled" value="1" <?php checked( (bool) get_option( self::OPT_ENABLED, true ) ); ?>>
					Quando MCP è OFF, non caricare i plugin selezionati (fuori dall'area admin)
				</label>
			</p>
			<p class="description">Non vengono disattivati: restano attivi e con le loro impostazioni, ma il sito non li carica finché MCP è OFF. Si riprendono da soli quando lo accendi.</p>
			<table class="widefat striped" style="max-width:760px;margin-top:8px">
				<thead><tr><th style="width:70px">Sospendi</th><th>Plugin attivo</th><th>Motivo</th></tr></thead>
				<tbody>
				<?php foreach ( $active as $b ) : ?>
					<?php
					$is     = in_array( $b, $suspended, true );
					$reason = '';
					if ( in_array( $b, $include, true ) ) {
						$reason = 'aggiunto a mano';
					} elseif ( in_array( $b, $exclude, true ) ) {
						$reason = 'escluso a mano';
					} elseif ( '' !== self::auto_reason( $b ) ) {
						$reason = self::auto_reason( $b );
					} elseif ( $is ) {
						$reason = 'richiede ' . implode( ', ', self::str_list( $requires[ $b ] ?? array() ) );
					}
					?>
					<tr>
						<td><input type="checkbox" name="plugins[]" value="<?php echo esc_attr( $b ); ?>" <?php checked( $is ); ?>></td>
						<td><strong><?php echo esc_html( (string) ( $all[ $b ]['Name'] ?? $b ) ); ?></strong><br><code><?php echo esc_html( $b ); ?></code></td>
						<td><?php echo esc_html( $reason ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( 'Salva plugin MCP' ); ?>
		</form>
		<?php
	}
}

MCP_Switch::init();
