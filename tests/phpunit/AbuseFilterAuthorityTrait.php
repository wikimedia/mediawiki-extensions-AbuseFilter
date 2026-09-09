<?php

declare( strict_types=1 );

use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\User\UserIdentityValue;

/**
 * Trait that provides mocked authorities with different permissions for
 * accessing filters and logs with various visibility restrictions.
 *
 * Call `::initializeAbuseFilterAuthorities` in `::setUpBeforeClass` (or in
 * `::addDBDataOnce`) before referencing the private static properties.
 */
trait AbuseFilterAuthorityTrait {

	/**
	 * Authority for a registered user without any permissions.
	 */
	private static Authority $authorityWithoutPermissions;

	/**
	 * Authority with permission to view public filters and logs, but not filters
	 * or logs with other visibility restrictions.
	 */
	private static Authority $authorityCanViewPublic;

	/**
	 * Authority with permission to view public and private filters and logs, but
	 * not those with other visibility restrictions.
	 */
	private static Authority $authorityCanViewPrivate;

	/**
	 * Authority with permission to edit public and private filters and view their
	 * logs, but not those with other visibility restrictions.
	 */
	private static Authority $authorityCanEditPrivate;

	/**
	 * Authority with permission to edit public and private filters, including
	 * those with restricted actions, and view their logs, but not those with
	 * other visibility restrictions.
	 */
	private static Authority $authorityCanEditRestricted;

	/**
	 * Authority with permission to view public and protected filters and logs,
	 * but not those with other visibility restrictions.
	 */
	private static Authority $authorityCanViewProtected;

	/**
	 * Authority with permission to edit public, private, and protected filters
	 * and view their logs, but not those with other visibility restrictions.
	 */
	private static Authority $authorityCanEditProtected;

	/**
	 * Authority with permission to view public and suppressed filters and logs,
	 * but not those with other visibility restrictions.
	 */
	private static Authority $authorityCanViewSuppressed;

	/**
	 * Authority with permission to edit public, private, and suppressed filters
	 * and view their logs, but not those with other visibility restrictions.
	 */
	private static Authority $authorityCanEditSuppressed;

	/**
	 * Authority with permission to view filters and logs with any visibility
	 * restrictions.
	 */
	private static Authority $authorityCanViewAll;

	/**
	 * Authority with permission to edit filters and view logs with any visibility
	 * restrictions.
	 */
	private static Authority $authorityCanEditAll;

	/**
	 * Initialize static authorities.
	 *
	 * - `self::$authorityWithoutPermissions`
	 * - `self::$authorityCanViewPublic`
	 * - `self::$authorityCanViewPrivate`
	 * - `self::$authorityCanEditPrivate`
	 * - `self::$authorityCanEditRestricted`
	 * - `self::$authorityCanViewProtected`
	 * - `self::$authorityCanEditProtected`
	 * - `self::$authorityCanViewSuppressed`
	 * - `self::$authorityCanEditSuppressed`
	 * - `self::$authorityCanViewAll`
	 * - `self::$authorityCanEditAll`
	 */
	private static function initializeAbuseFilterAuthorities(): void {
		$index = 0;
		$createAuthority = static function ( array $permissions ) use ( &$index ): Authority {
			return new SimpleAuthority(
				new UserIdentityValue( 500 + ++$index, "AbuseFilterAuthority $index" ),
				$permissions
			);
		};

		self::$authorityWithoutPermissions = $createAuthority( [] );
		self::$authorityCanViewPublic = $createAuthority( [
			'abusefilter-view',
			'abusefilter-log',
		] );

		$basicPerms = [
			'abusefilter-view',
			'abusefilter-log',
			'abusefilter-log-detail',
		];

		self::$authorityCanViewPrivate = $createAuthority( [
			...$basicPerms,
			'abusefilter-view-private',
			'abusefilter-log-private',
		] );
		self::$authorityCanEditPrivate = $createAuthority( [
			...$basicPerms,
			'abusefilter-modify',
		] );
		self::$authorityCanEditRestricted = $createAuthority( [
			...$basicPerms,
			'abusefilter-modify',
			'abusefilter-modify-restricted',
		] );
		self::$authorityCanViewProtected = $createAuthority( [
			...$basicPerms,
			'abusefilter-access-protected-vars',
		] );
		self::$authorityCanEditProtected = $createAuthority( [
			...$basicPerms,
			'abusefilter-modify',
			'abusefilter-access-protected-vars',
		] );
		self::$authorityCanViewSuppressed = $createAuthority( [
			...$basicPerms,
			'viewsuppressed',
			'abusefilter-hidden-log',
		] );
		self::$authorityCanEditSuppressed = $createAuthority( [
			...$basicPerms,
			'abusefilter-modify',
			'viewsuppressed',
			'abusefilter-hidden-log',
			'suppressrevision',
			'abusefilter-hide-log',
		] );
		self::$authorityCanViewAll = $createAuthority( [
			...$basicPerms,
			'abusefilter-view-private',
			'abusefilter-log-private',
			'abusefilter-access-protected-vars',
			'viewsuppressed',
			'abusefilter-hidden-log',
			'suppressrevision',
			'abusefilter-hide-log',
		] );
		self::$authorityCanEditAll = $createAuthority( [
			...$basicPerms,
			'abusefilter-modify',
			'abusefilter-modify-restricted',
			'abusefilter-access-protected-vars',
			'viewsuppressed',
			'abusefilter-hidden-log',
			'suppressrevision',
			'abusefilter-hide-log',
		] );
	}
}
