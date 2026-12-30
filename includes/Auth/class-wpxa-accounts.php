<?php
/**
 * Connected X account helpers and Pro extension hooks.
 *
 * @package WPXA
 */

namespace WPXA\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free plugin exposes a single connected account; Pro may filter more.
 */
final class Accounts {

	/**
	 * Whether any X account is available (Token_Store and/or wpxa_accounts).
	 */
	public static function is_connected(): bool {
		return array() !== self::list();
	}

	/**
	 * List accounts available for publishing / teasers.
	 *
	 * Default: the single OAuth-connected account when present.
	 *
	 * @return array<int,array{id:string,username:string,label:string,is_default:bool}>
	 */
	public static function list(): array {
		$tokens   = ( new Token_Store() )->get();
		$accounts = array();

		if ( '' !== $tokens['access_token'] ) {
			$username = (string) $tokens['username'];
			$user_id  = (string) $tokens['user_id'];
			$accounts[] = array(
				'id'         => '' !== $user_id ? $user_id : 'default',
				'username'   => $username,
				'label'      => '' !== $username
					? '@' . ltrim( $username, '@' )
					: __( 'Connected X account', 'radiancelux-article-publisher-for-x' ),
				'is_default' => true,
			);
		}

		/**
		 * Filter the list of X accounts available to the free plugin UI and API.
		 *
		 * Pro add-ons may append additional accounts. The free plugin ships with
		 * zero Pro/locked code — only this empty-by-default filter surface.
		 *
		 * @param array<int,array{id:string,username:string,label:string,is_default:bool}> $accounts Accounts.
		 */
		$filtered = apply_filters( 'wpxa_accounts', $accounts );
		if ( ! is_array( $filtered ) ) {
			return $accounts;
		}

		$out = array();
		foreach ( $filtered as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			$out[] = array(
				'id'         => $id,
				'username'   => isset( $row['username'] ) ? (string) $row['username'] : '',
				'label'      => isset( $row['label'] ) ? (string) $row['label'] : $id,
				'is_default' => ! empty( $row['is_default'] ),
			);
		}

		return $out;
	}

	/**
	 * Resolve which account to use for an operation.
	 *
	 * @param array<string,mixed> $context Context: post_id, operation, requested_account_id.
	 * @return array{id:string,username:string,label:string,is_default:bool}|\WP_Error
	 */
	public static function resolve( array $context = array() ) {
		$accounts = self::list();
		$default  = null;

		foreach ( $accounts as $account ) {
			if ( ! empty( $account['is_default'] ) ) {
				$default = $account;
				break;
			}
		}
		if ( null === $default && ! empty( $accounts[0] ) ) {
			$default = $accounts[0];
		}

		$requested = isset( $context['requested_account_id'] ) ? (string) $context['requested_account_id'] : '';
		if ( '' !== $requested ) {
			$matched = null;
			foreach ( $accounts as $account ) {
				if ( $account['id'] === $requested ) {
					$matched = $account;
					break;
				}
			}
			if ( null === $matched ) {
				return new \WP_Error(
					'wpxa_unknown_account',
					__( 'Unknown X account.', 'radiancelux-article-publisher-for-x' ),
					array( 'status' => 400 )
				);
			}
			$default = $matched;
		}

		/**
		 * Filter the resolved X account for a publish/teaser/settings operation.
		 *
		 * @param array{id:string,username:string,label:string,is_default:bool}|null $account Default account or null.
		 * @param array<string,mixed>                                                 $context Operation context.
		 */
		$resolved = apply_filters( 'wpxa_resolve_account', $default, $context );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		if ( ! is_array( $resolved ) || '' === (string) ( $resolved['id'] ?? '' ) ) {
			return new \WP_Error(
				'wpxa_not_connected',
				__( 'Not connected to X.', 'radiancelux-article-publisher-for-x' ),
				array( 'status' => 401 )
			);
		}

		return array(
			'id'         => (string) $resolved['id'],
			'username'   => (string) ( $resolved['username'] ?? '' ),
			'label'      => (string) ( $resolved['label'] ?? $resolved['id'] ),
			'is_default' => ! empty( $resolved['is_default'] ),
		);
	}
}
