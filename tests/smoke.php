<?php
// Test logici senza WordPress: php tests/smoke.php [percorso/mcp-switch.php]
// Con MCP_SWITCH_SIG=percorso/della/firma verifica anche la firma della release.

define( 'ABSPATH', '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
$GLOBALS['opts']    = array();
$GLOBALS['filters'] = array();
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['filters'][ $h ] = $cb; }
function add_action( $h, $cb, $p = 10, $n = 1 ) {}
function apply_filters( $h, $v ) { return $v; }
function get_current_user_id() { return 1; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
function get_site_option( $k, $d = false ) { return $d; }
function remove_filter( ...$a ) { return true; }
function is_admin() { return false; }
function is_multisite() { return false; }
class WP_REST_Request { public function __construct( public string $r ) {} public function get_route() { return $this->r; } }
class WP_Error { public function __construct( public $code, public $msg, public $data = null ) {} }

$file = $argv[1] ?? __DIR__ . '/../mcp-switch.php';
require $file;

$ok   = 0;
$fail = 0;
function t( string $name, bool $cond ): void {
	global $ok, $fail;
	echo ( $cond ? 'PASS' : 'FAIL' ) . " $name\n";
	$cond ? $ok++ : $fail++;
}
$ap  = $GLOBALS['filters']['wp_is_application_passwords_available'];
$pre = $GLOBALS['filters']['rest_pre_dispatch'];
$blocked = static fn( string $r ) => call_user_func( $pre, null, null, new WP_REST_Request( $r ) ) instanceof WP_Error;

// OFF
t( 'OFF di default', ! MCP_Switch::is_on() );
t( 'OFF: app password false', false === call_user_func( $ap, true ) );
foreach ( array( '/mcp/mcp-adapter-default-server', '/MCP/x', '//mcp//x', '/mcp', '/mcp/', '/elementor/mcp', '/elementor/mcp/x', '/Elementor//MCP/' ) as $r ) {
	t( "OFF: 403 su $r", $blocked( $r ) );
}
foreach ( array( '/mcp-switch/v1/status', '/wp/v2/posts', '/mcpx/y', '/elementor/v1/globals', '/elementor/mcpx' ) as $r ) {
	t( "OFF: non blocca $r", ! $blocked( $r ) );
}

// ON
MCP_Switch::turn_on();
t( 'ON dopo turn_on', MCP_Switch::is_on() );
t( 'ON: durata 3h', abs( MCP_Switch::remaining() - 3 * 3600 ) <= 1 );
t( 'ON: app password passa', true === call_user_func( $ap, true ) );
t( 'ON: route MCP passa', ! $blocked( '/mcp/x' ) );
MCP_Switch::extend();
t( 'Prolunga: 6h', abs( MCP_Switch::remaining() - 6 * 3600 ) <= 1 );
for ( $i = 0; $i < 10; $i++ ) {
	MCP_Switch::extend();
}
t( 'Prolunga: max 24h', MCP_Switch::remaining() <= 24 * 3600 );

// Scadenza
update_option( 'mcp_switch_enabled_until', time() - 1 );
t( 'Scaduto => OFF', ! MCP_Switch::is_on() );
t( 'Scaduto: app password false', false === call_user_func( $ap, true ) );

// Varie
t( 'Durata clamp 99->24', 24 === MCP_Switch::set_duration( 99 ) );
t( 'Durata clamp 0->1', 1 === MCP_Switch::set_duration( 0 ) );
t( 'Formato tempo', '3 h 00 min' === MCP_Switch::human_remaining( 3 * 3600 - 30 ) && '3 min' === MCP_Switch::human_remaining( 125 ) );
MCP_Switch::turn_off();
t( 'OFF manuale', ! MCP_Switch::is_on() );

// Sospensione plugin MCP
update_option( 'active_plugins', array( 'mcp-adapter/mcp-adapter.php', 'elementor/elementor.php', 'elementor-mcp/elementor-mcp.php', 'wpmcp/wpmcp.php', 'tools/tools.php', 'needs/needs.php', 'litespeed-cache/litespeed-cache.php', 'MCP_Tools.php' ) );
update_option( 'mcp_switch_plugins_scan', array( 'names' => array( 'tools/tools.php' ), 'requires' => array( 'needs/needs.php' => array( 'mcp-adapter' ) ) ) );
$f = MCP_Switch_Plugins::filter_active( get_option( 'active_plugins' ) );
t( 'Plugin: sospeso mcp-adapter', ! in_array( 'mcp-adapter/mcp-adapter.php', $f, true ) );
t( 'Plugin: sospeso elementor-mcp', ! in_array( 'elementor-mcp/elementor-mcp.php', $f, true ) );
t( 'Plugin: sospeso file singolo MCP_Tools.php', ! in_array( 'MCP_Tools.php', $f, true ) );
t( 'Plugin: sospeso per nome (intestazione)', ! in_array( 'tools/tools.php', $f, true ) );
t( 'Plugin: sospeso chi richiede mcp-adapter', ! in_array( 'needs/needs.php', $f, true ) );
t( 'Plugin: Elementor resta', in_array( 'elementor/elementor.php', $f, true ) );
t( 'Plugin: LiteSpeed resta', in_array( 'litespeed-cache/litespeed-cache.php', $f, true ) );
t( 'Plugin: "wpmcp" non è la parola MCP, resta', in_array( 'wpmcp/wpmcp.php', $f, true ) );
$saved = MCP_Switch_Plugins::preserve_active( array_merge( $f, array( 'nuovo/nuovo.php' ) ) );
t( 'Plugin: salvataggio da OFF non disattiva i sospesi', in_array( 'mcp-adapter/mcp-adapter.php', $saved, true ) && in_array( 'needs/needs.php', $saved, true ) && in_array( 'nuovo/nuovo.php', $saved, true ) );
update_option( 'mcp_switch_plugins_exclude', array( 'mcp-adapter/mcp-adapter.php' ) );
$f = MCP_Switch_Plugins::filter_active( get_option( 'active_plugins' ) );
t( 'Plugin: escluso a mano resta caricato', in_array( 'mcp-adapter/mcp-adapter.php', $f, true ) );
t( 'Plugin: escluso il padre, il dipendente resta', in_array( 'needs/needs.php', $f, true ) );
update_option( 'mcp_switch_plugins_exclude', array() );
update_option( 'mcp_switch_plugins_include', array( 'litespeed-cache/litespeed-cache.php' ) );
$f = MCP_Switch_Plugins::filter_active( get_option( 'active_plugins' ) );
t( 'Plugin: aggiunto a mano viene sospeso', ! in_array( 'litespeed-cache/litespeed-cache.php', $f, true ) );
update_option( 'mcp_switch_plugins_include', array() );
update_option( 'mcp_switch_plugins_enabled', 1 );
update_option( 'mcp_switch_plugins_failsafe', array( 't' => time(), 'msg' => 'x' ) );
t( 'Plugin: failsafe disattiva la sospensione', ! MCP_Switch_Plugins::enabled() );
delete_option( 'mcp_switch_plugins_failsafe' );
t( 'Plugin: sospensione attiva di default', MCP_Switch_Plugins::enabled() );

// Updater
$src = file_get_contents( $file );
t( 'Updater: versione nel file = VERSION', MCP_Switch_Updater::parse_version( $src ) === MCP_Switch::VERSION );
t( 'Updater: file estraneo rifiutato', '' === MCP_Switch_Updater::parse_version( "<?php\n/*\n * Plugin Name: Altro\n * Version: 9.9.9\n */" ) );
t( 'Updater: firma falsa rifiutata', ! MCP_Switch_Updater::verify_signature( $src, base64_encode( str_repeat( 'x', 64 ) ) ) );
t( 'Updater: firma non base64 rifiutata', ! MCP_Switch_Updater::verify_signature( $src, '***' ) );
$sig = getenv( 'MCP_SWITCH_SIG' );
if ( $sig ) {
	t( 'Updater: firma della release valida', MCP_Switch_Updater::verify_signature( $src, (string) file_get_contents( $sig ) ) );
	t( 'Updater: file modificato rifiutato', ! MCP_Switch_Updater::verify_signature( $src . ' ', (string) file_get_contents( $sig ) ) );
}

echo "\n$ok pass, $fail fail\n";
exit( $fail ? 1 : 0 );
