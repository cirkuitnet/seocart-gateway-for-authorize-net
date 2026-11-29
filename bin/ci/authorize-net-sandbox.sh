#!/bin/sh
# shellcheck disable=SC2154 # The paths and helpers of SEOCart's lib are assigned there.
#
# Authorize.Net's steps of the Authorize.Net sandbox workflow (.github/workflows/authorize-net-sandbox.yml), run from
# the directory that holds the extension's checkout and SEOCart's beside it, as ext/ and seocart/ are on the runner:
#
#   sh ext/bin/ci/authorize-net-sandbox.sh <step>
#
#   check-secrets   Fails, naming the secret and never its value, when AUTHORIZE_NET_API_KEY (the
#                   sandbox account's API Login ID) or AUTHORIZE_NET_TRANSACTION_KEY is empty. It runs
#                   before SEOCart is checked out, so it alone does without SEOCart's lib.
#   settings        Writes the one file of sandbox settings the tests read, readable by its owner
#                   alone, in the work directory: the API Login ID and the transaction key, the
#                   Signature Key (AUTHORIZE_NET_SIGNATURE_KEY, or, without it, a stand-in generated
#                   here, so the gateway can be configured while the webhooks part runs nothing) and the
#                   account's country; then reads the account's public client key from Authorize.Net
#                   into it (tests/Integration/Live/merchant-details.php), failing when the account is
#                   in Test Mode, processes no US dollars or has no public client key. Also notes the
#                   time it began, before which the job sends Authorize.Net nothing, and starts the
#                   run list and the report the live tests write to.
#   configure       Configures the checkout's site's gateway in test mode from the settings file.
#                   Installs and builds nothing: the file holds the sandbox account's transaction key.
#   checkout        Runs the checkout's browser tests (tests/browser/specs) once against that site,
#                   with the run's nonce; they must run and pass, none skipped.
#   cleanup         Puts the Authorize.Net payments of the checkout's site, when the job has one, on the
#                   run list, whatever became of the job's steps; voids what the run left unsettled at
#                   Authorize.Net, the payments the settled-refunds part leaves to settle aside, as they
#                   are on no run list (no webhook, key or setting of the account is created or
#                   changed); then stops the site's server, and removes the settings file, the run list,
#                   the report and the site. When the site's payments cannot be listed, it still voids
#                   what the list names, then fails, saying why, and keeps those files and the site for
#                   the clean-up to run again.
#   cleanup since-start
#                   The same, sweeping in also each unsettled transaction of the store's that
#                   Authorize.Net lists as submitted since the settings step began: a conformance
#                   scenario that fails before its end records no tape, so what it made is on no run
#                   list. The payments the settled-refunds part leaves to settle, and refunds of them,
#                   which its job may be making at the same time, are never swept in.
#
# Every other step is SEOCart's (seocart/bin/ci/extension-live.sh), and so are the helpers and
# paths below that this script does not define (seocart/bin/ci/extension-live-lib.sh). Nothing here
# prints a login ID, a key, a nonce or a card number: Playwright's output passes through the guard
# of the plugin's declaration (tests/live.php), and the shell never traces its commands.

set -eu

ext=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
core=$(CDPATH='' cd -- "$ext/../seocart" 2>/dev/null && pwd) || core=$ext/../seocart
# The clean-up runs whatever became of the job's steps. Without SEOCart's lib, SEOCart was never
# checked out, and the settings step, which always comes after that checkout, never ran.
if [ "${1:-}" = cleanup ] && [ ! -f "$core/bin/ci/extension-live-lib.sh" ]; then
	echo 'cleanup: SEOCart was not checked out, so no settings file was written and nothing was sent to Authorize.Net.'
	exit 0
fi
# shellcheck source=/dev/null
[ "${1:-}" = check-secrets ] || . "$core/bin/ci/extension-live-lib.sh"

# Fails when a secret is empty: require_secret <name> <value>. The message names the secret, never
# the value. A function's arguments stay in this shell: no process list shows them.
require_secret() {
	if [ -z "$2" ]; then
		printf '::error::The secret %s is empty: the repository'\''s Actions secrets must hold it.\n' "$1"
		return 1
	fi
}

check_secrets() {
	status=0
	require_secret AUTHORIZE_NET_API_KEY "${AUTHORIZE_NET_API_KEY:-}" || status=1
	require_secret AUTHORIZE_NET_TRANSACTION_KEY "${AUTHORIZE_NET_TRANSACTION_KEY:-}" || status=1
	[ "$status" -eq 0 ] || exit 1
	echo 'Both secrets are set: AUTHORIZE_NET_API_KEY and AUTHORIZE_NET_TRANSACTION_KEY.'
}

write_settings() {
	check_secrets
	umask 077
	mkdir -p "$work"
	# Before anything of this job reaches Authorize.Net: where cleanup since-start sweeps from.
	date -u '+%Y-%m-%dT%H:%M:%SZ' >"$work/started"
	signature_key=${AUTHORIZE_NET_SIGNATURE_KEY:-}
	if [ -z "$signature_key" ]; then
		# A Signature Key of Authorize.Net's shape that signs nothing Authorize.Net sends: the gateway
		# can be configured, and the webhooks part runs nothing without the secret.
		signature_key=$(od -An -N64 -tx1 /dev/urandom | tr -d ' \n' | tr 'a-f' 'A-F')
		mask "$signature_key"
		echo 'AUTHORIZE_NET_SIGNATURE_KEY is not set: the settings file holds a Signature Key generated for this run, and the webhooks part runs nothing.'
	fi
	# jq reads the values from its environment: none is an argument a process list would show.
	SEOCART_SIGNATURE_KEY=$signature_key jq -n '{
		api_login_id: env.AUTHORIZE_NET_API_KEY,
		transaction_key: env.AUTHORIZE_NET_TRANSACTION_KEY,
		client_key: "",
		webhook_secret: env.SEOCART_SIGNATURE_KEY,
		account_country: "US"
	}' >"$settings"
	chmod 600 "$settings"
	php "$ext/tests/Integration/Live/merchant-details.php" "$settings" --write-client-key
	: >"$run_list"
	: >"$report"
	chmod 600 "$run_list" "$report"
	echo 'The settings file is written, readable by its owner alone: api_login_id, transaction_key, client_key (read from the account), webhook_secret, account_country.'
}

# Configures the site's gateway from the settings file, once it is written; nothing is installed or
# built from then on.
configure() {
	[ -f "$settings" ] || fail 'The settings file is missing: run the settings step first.'
	[ -f "$site_env" ] || fail 'The site is missing: run the site step first.'
	site_wp seocart gateway configure authorize_net --mode=test --from-file="$settings" --user=admin </dev/null
	echo 'The gateway takes payments in test mode.'
}

# Runs the checkout's browser tests against the site, once, their output filtered and kept:
# browser_tests <kept output>. The site's address and administrator, the settings file's path,
# which the tests give PHP to read the public settings from, and the run's nonce: none is an
# argument a process list would show. Playwright is run as the set-up installed it, never through
# npx, which would fetch a package it did not find.
browser_tests() {
	(
		cd "$ext/tests/browser"
		set -a
		# shellcheck disable=SC1090 # The site's file, written by the site step.
		. "$site_env"
		set +a
		SEOCART_TAPE_SETTINGS=$settings
		SEOCART_TAPE_NONCE=$(nonce)
		export SEOCART_TAPE_SETTINGS SEOCART_TAPE_NONCE
		filtered "$1" node_modules/.bin/playwright test --config playwright.config.mjs --forbid-only
	)
}

# Adds the site's Authorize.Net payments to the run list, each as the transaction's id and the
# store's uuid, once: a payment harvested again is still one line. Fails when WP-CLI does: its
# caller tests the status, so stop-on-error is off here, and each command's status is tested where
# it is run, none in a pipe.
harvest_site() {
	prefix=$(site_wp db prefix </dev/null) || return 1
	site_wp db query "SELECT provider_intent_id, uuid FROM ${prefix}seocart_payment_intents WHERE gateway_id = 'authorize_net' AND provider_intent_id REGEXP '^[1-9][0-9]{5,11}\$'" \
		--skip-column-names </dev/null >"$work/site-payments" || return 1
	tr '\t' ' ' <"$work/site-payments" >>"$run_list" || return 1
	sort -u -o "$run_list" "$run_list" || return 1
	echo "$(grep -c '^[1-9][0-9]\{5,11\} ' "$run_list" || true) Authorize.Net transactions on the run list."
}

checkout() {
	[ -f "$settings" ] || fail 'The settings file is missing: run the settings step first.'
	[ -f "$site_env" ] || fail 'The site is missing: run the site step first.'
	status=0
	browser_tests "$work/checkout.out" || status=$?
	passed=$(count "$work/checkout.out" passed)
	skipped=$(count "$work/checkout.out" skipped)
	if [ "${passed:-0}" -eq 0 ] || [ "${skipped:-0}" -ne 0 ]; then
		printf '::error::The checkout'\''s browser tests passed %s and skipped %s: they must run and pass.\n' "${passed:-0}" "${skipped:-0}"
		status=1
	fi
	output tests "${passed:-0}"
	output skipped "${skipped:-0}"
	echo "The checkout's browser tests: ${passed:-0} passed, ${skipped:-0} skipped."
	return "$status"
}

cleanup() {
	status=0
	harvested=true
	if [ -f "$settings" ]; then
		# The checkout's site holds the payments its tests made, even when a step failed or the job
		# ran out of time before they were listed: they are listed before anything is voided.
		if [ -f "$site_env" ]; then
			harvest_site || harvested=false
		fi
		since=''
		if [ "${1:-}" = since-start ]; then
			since=--since=$(cat "$work/started") || status=1
		fi
		php "$ext/tests/Integration/Live/cleanup.php" "$settings" "$run_list" ${since:+"$since"} || status=$?
	else
		echo 'cleanup: no settings file, so this job made no request to Authorize.Net.'
	fi
	if [ -f "$work/server.pid" ]; then
		kill "$(cat "$work/server.pid")" 2>/dev/null || true
		rm -f "$work/server.pid"
	fi
	if [ "$harvested" = false ]; then
		# What the site's payments authorized may still be held: what the clean-up needs to run again
		# once the site answers is kept.
		printf '::error::The site'\''s Authorize.Net payments could not be put on the run list, so what they authorized may still be held: the settings file, the run list and the site are kept in %s, for the clean-up to run again once the site answers.\n' "$work"
		return 1
	fi
	rm -rf "$work"
	return "$status"
}

case ${1:-} in
	check-secrets) check_secrets ;;
	settings) write_settings ;;
	configure) configure ;;
	checkout) checkout ;;
	cleanup) cleanup "${2:-}" ;;
	*) fail 'usage: authorize-net-sandbox.sh check-secrets|settings|configure|checkout|cleanup [since-start]' ;;
esac
