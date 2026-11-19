<?php

namespace MediaWiki\Extension\AbuseFilter;

use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Permissions\Authority;
use Wikimedia\Rdbms\DBConnectionError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Factory used for constructing query expressions for filtering records in
 * the abuse_filter_log table.
 */
class AbuseLogConditionFactory {

	public const SERVICE_NAME = 'AbuseFilterAbuseLogConditionFactory';

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly CentralDBManager $centralDBManager,
		private readonly AbuseFilterPermissionManager $afPermissionManager,
		private readonly FilterLookup $filterLookup,
	) {
	}

	/**
	 * Returns the conditions that remove the log entries of filters that the authority cannot see.
	 * These are the protected filters with variables that the authority cannot see. This must agree
	 * with {@see AbuseFilterPermissionManager::canSeeHitsOfFilter()}.
	 *
	 * @return \Wikimedia\Rdbms\IExpression[]
	 */
	public function getFilterVisibilityConds( Authority $authority ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$conds = [];

		$localIds = $this->getHiddenFilterIds( $dbr, $authority );
		if ( $localIds ) {
			$conds[] = $dbr->expr( 'afl_global', '!=', 0 )
				->or( 'afl_filter_id', '!=', $localIds );
		}

		try {
			$globalIds = $this->getHiddenFilterIds(
				$this->centralDBManager->getConnection( DB_REPLICA ),
				$authority
			);
			if ( $globalIds ) {
				$conds[] = $dbr->expr( 'afl_global', '!=', 1 )
					->or( 'afl_filter_id', '!=', $globalIds );
			}
		} catch ( CentralDBNotAvailableException | DBConnectionError ) {
			// The central database is not configured or not available. We do not know which global
			// filters are restricted, so remove all entries of global filters.
			$conds[] = $dbr->expr( 'afl_global', '=', 0 );
		}

		return $conds;
	}

	/**
	 * Get the IDs of the protected filters in the given database (local or central) with log
	 * entries that the authority cannot see.
	 *
	 * @return int[]
	 */
	private function getHiddenFilterIds( IReadableDatabase $filterDbr, Authority $authority ): array {
		// Without the general right, the authority cannot see any protected filter.
		$canViewSomeProtected = $this->afPermissionManager->canViewProtectedVariables( $authority, [] )->isGood();

		// With the general right, the rules of each protected filter are needed for the check of its
		// variables. Load them in this query, and not with one query for each filter.
		$queryBuilder = $canViewSomeProtected
			? $this->filterLookup->getAbuseFilterQueryBuilder( $filterDbr )
			: $filterDbr->newSelectQueryBuilder()->select( [ 'af_id', 'af_hidden' ] )->from( 'abuse_filter' );

		// List all protected filters and use their IDs as a condition. The number of protected
		// filters on a wiki must stay small enough that this query is not expensive.
		$res = $queryBuilder
			->where( $filterDbr->bitAnd( 'af_hidden', Flags::FILTER_USES_PROTECTED_VARS ) . ' != 0' )
			->caller( __METHOD__ )
			->fetchResultSet();

		$ids = [];
		foreach ( $res as $row ) {
			$canSeeProtectedFilter = $canViewSomeProtected &&
				$this->afPermissionManager->canSeeHitsOfFilter(
					$authority,
					// The actions of the filter are not needed here.
					$this->filterLookup->filterFromRow( $row, [] )
				);
			if ( !$canSeeProtectedFilter ) {
				$ids[] = (int)$row->af_id;
			}
		}
		return $ids;
	}
}
