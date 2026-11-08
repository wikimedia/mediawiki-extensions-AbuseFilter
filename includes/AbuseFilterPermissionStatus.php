<?php

namespace MediaWiki\Extension\AbuseFilter;

use LogicException;
use MediaWiki\Block\Block;
use MediaWiki\Html\Html;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Message\Message;
use StatusValue;
use Wikimedia\Message\MessageSpecifier;

/**
 * Type-safe StatusValue holding the result of a permission check performed in AbuseFilterPermissionManager.
 *
 * Modified copy of the CheckUserPermissionStatus from mediawiki/extensions/CheckUser.
 *
 * @template T
 * @inherits StatusValue<T>
 */
class AbuseFilterPermissionStatus extends StatusValue {
	/** @var Block|null The user block, if any, that caused this permission check to fail. */
	private ?Block $block = null;

	/** @var string|null The missing permission - if applicable - that caused this permission check to fail. */
	private ?string $permission = null;

	/**
	 * @suppress PhanGenericConstructorTypes
	 */
	protected function __construct() {
		// Use typed static factory methods.
	}

	/**
	 * Create a new fatal AbuseFilterPermissionStatus instance holding an user block.
	 *
	 * @param Block $block The block that caused the permission check to fail.
	 * @return AbuseFilterPermissionStatus
	 */
	public static function newBlockedError( Block $block ): AbuseFilterPermissionStatus {
		$status = new static();
		$status->block = $block;
		$status->ok = false;

		return $status;
	}

	/**
	 * Create a new fatal AbuseFilterPermissionStatus instance holding a permission error.
	 *
	 * @param string $permission The missing permission.
	 * @return AbuseFilterPermissionStatus
	 */
	public static function newPermissionError( string $permission ): AbuseFilterPermissionStatus {
		$status = new static();
		$status->permission = $permission;
		$status->ok = false;

		return $status;
	}

	/**
	 * Get the block that caused this permission check to fail.
	 *
	 * @return Block|null
	 */
	public function getBlock(): ?Block {
		return $this->block;
	}

	/**
	 * Get the missing permission that caused this check to fail.
	 *
	 * @return string|null
	 */
	public function getPermission(): ?string {
		return $this->permission;
	}

	/**
	 * Sets the block that caused the permission check to fail.
	 *
	 * Use this method if you are modifying an existing instance of the {@link AbuseFilterPermissionStatus}.
	 * Otherwise, it is recommended to use {@link AbuseFilterPermissionStatus::newBlockedError}.
	 *
	 * @param Block $block
	 */
	public function setBlock( Block $block ) {
		$this->ok = false;
		$this->block = $block;
	}

	/**
	 * Sets the missing permission that caused this check to fail.
	 *
	 * Use this method if you are modifying an existing instance of the {@link AbuseFilterPermissionStatus}.
	 * Otherwise, it is recommended to use {@link AbuseFilterPermissionStatus::newPermissionError}.
	 *
	 * @param string $permission
	 */
	public function setPermission( string $permission ) {
		$this->ok = false;
		$this->permission = $permission;
	}

	/**
	 * Get a message containing a list of errors associated with this status.
	 *
	 * The message identified by `$msgKey` is expected to accept two parameters:
	 * - `$1`: An HTML unordered list containing the error messages.
	 * - `$2`: The number of errors in the list.
	 *
	 * The returned message has these parameters already populated.
	 *
	 * @param string $msgKey The message key to use as a wrapper around the error list.
	 * @param MessageLocalizer $localizer
	 * @return Message
	 * @throws LogicException If this status is Good.
	 */
	public function getErrorListMessage( string $msgKey, MessageLocalizer $localizer ): Message {
		if ( $this->isGood() ) {
			throw new LogicException( '::getErrorListMessage should not be called for a Good status' );
		}

		$errors = $this->getMessages();
		if ( $this->getPermission() !== null ) {
			$errors[] = $localizer->msg(
				'permissionserrorstext-withaction-noreason',
				$localizer->msg( "action-{$this->getPermission()}" )->plain()
			);
		}
		if ( $this->getBlock() !== null ) {
			$errors[] = $localizer->msg( 'apierror-blocked' );
		}

		$listItems = array_map(
			static fn ( MessageSpecifier $msg ) => Html::rawElement( 'li', [], $localizer->msg( $msg )->parse() ),
			$errors
		);
		return $localizer->msg( $msgKey )
			->rawParams( Html::rawElement( 'ul', [], implode( '', $listItems ) ) )
			->params( count( $listItems ) );
	}
}
