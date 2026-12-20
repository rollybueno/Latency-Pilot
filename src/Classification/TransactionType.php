<?php
/**
 * Transaction types.
 *
 * @package LatencyPilot
 */

declare( strict_types = 1 );

namespace LatencyPilot\Classification;

/**
 * Transaction type identifiers.
 */
final class TransactionType {

	public const FRONTEND   = 'frontend';
	public const ADMIN      = 'admin';
	public const AJAX       = 'ajax';
	public const REST       = 'rest';
	public const CRON       = 'cron';
	public const ADMIN_POST = 'admin_post';
	public const CLI        = 'cli';
	public const LOGIN      = 'login';
	public const XMLRPC     = 'xmlrpc';

	/**
	 * All types.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::FRONTEND,
			self::ADMIN,
			self::AJAX,
			self::REST,
			self::CRON,
			self::ADMIN_POST,
			self::CLI,
			self::LOGIN,
			self::XMLRPC,
		);
	}
}
