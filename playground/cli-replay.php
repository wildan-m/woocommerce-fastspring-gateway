<?php
/**
 * Runs "wp fsg replay" from the blueprint, against the order seed.php set aside for it.
 *
 * The blueprint cannot know the order id in advance, so this file reads it from
 * state.json and runs the real command through WP-CLI. The server is not listening
 * yet while the blueprint runs, so the delivery is dispatched in-process; the
 * signing and the endpoint are the same as over HTTP. The output is kept in
 * /seed/cli-replay.txt for the check script.
 *
 * wp eval-file evaluates the file body, so it cannot declare strict_types.
 *
 * @package Kernfield\FastSpringGateway
 */

$kf_state = json_decode( (string) file_get_contents( '/seed/state.json' ), true );
$kf_order = is_array( $kf_state ) ? (int) ( $kf_state['orders']['cli']['id'] ?? 0 ) : 0;

$kf_result = WP_CLI::runcommand(
	sprintf( 'fsg replay /seed/order-completed-cli.json --order=%d --in-process', $kf_order ),
	array(
		'launch'     => false,
		'return'     => 'all',
		'exit_error' => false,
	)
);

file_put_contents(
	'/seed/cli-replay.txt',
	sprintf( "exit %d\n%s\n%s\n", $kf_result->return_code, trim( $kf_result->stdout ), trim( $kf_result->stderr ) )
);
