<?php
/**
 * StandIns: the public settings a recording and its replay configure the gateway with in place of the sandbox account's
 *
 * @package SEOCart\GatewayForAuthorizeNet
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\GatewayForAuthorizeNet\Tests\Support;

/**
 * The stand-ins of the sandbox account's two public settings, which a tape's settings keep in place of the account's own.
 *
 * Owns one fact: what the tapes say the account's public settings were. Neither is a secret, but
 * neither is the repository's to publish, and no recorded body needs them: the login ID in a body is
 * a placeholder, and no request the gateway sends carries the public client key. SEOCart's tape
 * scanner reads a field named `client_key` as a credential's, where an opaque value of 20 characters
 * or more is refused whatever it is declared to be, so the recording configures the gateway with
 * this shorter client key from the start (AuthorizeNetSuiteDeclarations::recordingSettings()); only
 * Accept.js, in the browser, is given the account's own. tests/Support/write-stand-ins.php writes the
 * login ID's once the recording is made.
 *
 * @since 0.2.0
 */
final class StandIns {

	/**
	 * The API login ID a tape's settings keep.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const API_LOGIN_ID = 'StandInLoginId';

	/**
	 * The public client key a recording configures the gateway with and a tape's settings keep: fewer than 20 characters.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLIENT_KEY = 'StandInClientKey';
}
