<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Permissions;

use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionManager;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionStatus as AFPermissionStatus;
use MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesRegistry;
use MediaWiki\Extension\AbuseFilter\Filter\AbstractFilter;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\HistoryFilter;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\ServiceNames;
use MediaWiki\Permissions\Authority;

/**
 * This class determines whether a user can view or edit a given filter, taking into account
 * both the user's rights and the filter's properties.
 *
 * @since 1.48
 */
class FilterAccessManager {
	public const string SERVICE_NAME = ServiceNames::FilterAccessManager;

	/**
	 * Defer block checks so that users who lack the required permissions are not told that
	 * they would be able to view/edit the filter if they were not blocked.
	 */
	private const bool NO_BLOCKCHECK = false;

	public function __construct(
		private readonly ConsequencesRegistry $consRegistry,
		private readonly FilterLookup $filterLookup,
		private readonly AbuseFilterPermissionManager $afPermManager,
	) {
	}

	/**
	 * Returns `true` if the given non-Good `AbuseFilterPermissionStatus` only contains
	 * a block error.
	 */
	private static function isBlockOnlyError( AFPermissionStatus $status ): bool {
		return $status->getMessages() === [] &&
			$status->getPermission() === null &&
			$status->getBlock() !== null;
	}

	/**
	 * Checks whether the authority can view the given filter.
	 *
	 * If error details are not required, use {@link canView} instead.
	 *
	 * @return AFPermissionStatus The `::$statusData` property is always an array containing a
	 *   string `cause` value. This value is an empty string if the status is good, or identifies
	 *   the reason for the error otherwise: `view-view`, `view-private`, `view-suppressed`,
	 *   `view-protected`, or `view-blocked`.
	 */
	public function canViewStatus( Authority $authority, AbstractFilter $filter ): AFPermissionStatus {
		$ret = AFPermissionStatus::newGood();
		$ret->statusData = [ 'cause' => '' ];

		if ( !$authority->isAllowed( 'abusefilter-view' ) ) {
			$ret->statusData['cause'] = 'view-view';
			$ret->setPermission( 'abusefilter-view' );
			return $ret;
		}

		$filtersToCheck = [ $filter ];
		if ( $filter instanceof HistoryFilter ) {
			// Also check the current version of the filter
			$filtersToCheck[] = $this->filterLookup->getFilter( $filter->getID(), $filter->isGlobal() );
		}

		$allFiltersPublic = true;
		$block = null;
		foreach ( $filtersToCheck as $filterToCheck ) {
			if ( $filterToCheck->getPrivacyLevel() === Flags::FILTER_PUBLIC ) {
				continue;
			}
			$allFiltersPublic = false;

			if (
				$filterToCheck->isHidden() &&
				!$this->afPermManager->canViewPrivateFilters( $authority, self::NO_BLOCKCHECK )
			) {
				$ret->statusData['cause'] = 'view-private';
				$ret->setPermission( 'abusefilter-view-private' );
				return $ret;
			}

			if (
				$filterToCheck->isSuppressed() &&
				!$this->afPermManager->canViewSuppressed( $authority, self::NO_BLOCKCHECK )
			) {
				$ret->statusData['cause'] = 'view-suppressed';
				$ret->fatal( 'abusefilter-error-cannot-view-suppressed' );
				return $ret;
			}

			if ( $filterToCheck->isProtected() ) {
				// Keep this check at the bottom because the AbuseFilterCanViewProtectedVariables hook
				// might return a user-blocked error
				$pvStatus = $this->afPermManager->canViewProtectedVariablesInFilter( $authority, $filterToCheck );

				if ( !$pvStatus->isGood() ) {
					if ( $pvStatus->statusData !== null && !is_array( $pvStatus->statusData ) ) {
						// @codeCoverageIgnoreStart
						throw new \UnexpectedValueException( 'Expected statusData to be an array or null' );
						// @codeCoverageIgnoreEnd
					}
					$pvStatus->statusData ??= [];

					if ( !self::isBlockOnlyError( $pvStatus ) ) {
						$pvStatus->statusData['cause'] = 'view-protected';
						return $pvStatus;
					}

					$pvBlock = $pvStatus->getBlock();
					if ( !$pvBlock->isSitewide() ) {
						// $pvStatus only contains a block error and the block isn't sitewide
						$pvStatus->statusData['cause'] = 'view-blocked';
						return $pvStatus;
					}

					// Fall through if the error status only contains a sitewide block
					$block ??= $pvBlock;
				}
			}
		}

		if ( $allFiltersPublic ) {
			// Public filters can be viewed regardless of the user's block status
			return $ret;
		}

		$block ??= $authority->getBlock();
		if ( $block !== null && $block->isSitewide() ) {
			$ret->statusData['cause'] = 'view-blocked';
			$ret->setBlock( $block );
		}

		return $ret;
	}

	/**
	 * Checks whether the authority can view the given filter.
	 *
	 * If error details are required, use {@link canViewStatus} instead.
	 */
	public function canView( Authority $authority, AbstractFilter $filter ): bool {
		return $this->canViewStatus( $authority, $filter )->isGood();
	}

	/**
	 * Checks whether the authority can edit the given filter.
	 *
	 * If error details are not required, use {@link canEdit} instead.
	 *
	 * @param Authority $authority
	 * @param AbstractFilter $filter
	 * @param array{checkView?:bool} $options Additional options:
	 *   - `checkView`: Whether to check view permissions (defaults to `true`). Set this to `false`
	 *     only when the caller handles the skipped checks separately.
	 * @return AFPermissionStatus The `::$statusData` property is always an array containing a
	 *   string `cause` value. This value is an empty string if the status is good, or identifies
	 *   the reason for the error otherwise: `edit-edit`, `edit-global`, `edit-restricted`,
	 *   `edit-suppressed`, or `edit-blocked`.
	 *
	 *   The value may also be one of the `view-*` values if the user cannot view the filter.
	 *   See `::canViewStatus` for details.
	 * @see self::canViewStatus
	 */
	public function canEditStatus(
		Authority $authority, AbstractFilter $filter, array $options = []
	): AFPermissionStatus {
		$options += [ 'checkView' => true ];

		if ( $options['checkView'] ) {
			$viewStatus = $this->canViewStatus( $authority, $filter );
			if ( !$viewStatus->isGood() ) {
				// View access is a prerequisite for editing a filter. No fall-through is needed for block
				// errors here because they indicate that the $filter (or a historical $filter's current
				// revision) is non-public and $authority lacks permission to view it.
				return $viewStatus;
			}
		}

		$ret = AFPermissionStatus::newGood();
		$ret->statusData = [ 'cause' => '' ];

		if ( !$options['checkView'] && !$authority->isAllowed( 'abusefilter-view' ) ) {
			// abusefilter-view is a prerequisite for abusefilter-modify
			$ret->statusData['cause'] = 'view-view';
			$ret->setPermission( 'abusefilter-view' );
			return $ret;
		}
		if ( !$this->afPermManager->canEdit( $authority, self::NO_BLOCKCHECK ) ) {
			$ret->statusData['cause'] = 'edit-edit';
			$ret->setPermission( 'abusefilter-modify' );
			return $ret;
		}

		$filtersToCheck = [ $filter ];
		if ( $filter instanceof HistoryFilter ) {
			$filtersToCheck[] = $this->filterLookup->getFilter( $filter->getID(), $filter->isGlobal() );
		}

		foreach ( $filtersToCheck as $filterToCheck ) {
			if (
				$filterToCheck->isGlobal() &&
				!$this->afPermManager->canEditGlobal( $authority, self::NO_BLOCKCHECK )
			) {
				$ret->statusData['cause'] = 'edit-global';
				$ret->setPermission( 'abusefilter-modify-global' );
				return $ret;
			}

			if (
				$this->consRegistry->filterRestrictedActionNames( $filterToCheck->getActionsNames() ) !== [] &&
				!$this->afPermManager->canEditFilterWithRestrictedActions( $authority, self::NO_BLOCKCHECK )
			) {
				$ret->statusData['cause'] = 'edit-restricted';
				$ret->setPermission( 'abusefilter-modify-restricted' );
				return $ret;
			}

			if (
				$filterToCheck->isSuppressed() &&
				!$this->afPermManager->canSuppress( $authority, self::NO_BLOCKCHECK )
			) {
				$ret->statusData['cause'] = 'edit-suppressed';
				$ret->fatal( 'abusefilter-error-cannot-edit-suppressed' );
				return $ret;
			}
		}

		$block = $authority->getBlock();
		if ( $block !== null && $block->isSitewide() ) {
			$ret->statusData['cause'] = 'edit-blocked';
			$ret->setBlock( $block );
		}

		return $ret;
	}

	/**
	 * Checks whether the authority can edit the given filter.
	 *
	 * If error details are required, use {@link canEditStatus} instead.
	 */
	public function canEdit( Authority $authority, AbstractFilter $filter ): bool {
		return $this->canEditStatus( $authority, $filter )->isGood();
	}
}
