<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration;

use Generator;
use InvalidArgumentException;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\CentralDBNotAvailableException;
use MediaWiki\Extension\AbuseFilter\Filter\AbstractFilter;
use MediaWiki\Extension\AbuseFilter\Filter\ClosestFilterVersionNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\ExistingFilter;
use MediaWiki\Extension\AbuseFilter\Filter\Filter;
use MediaWiki\Extension\AbuseFilter\Filter\FilterNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\FilterVersionNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\HistoryFilter;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\GlobalNameUtils;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @group Database
 * @covers \MediaWiki\Extension\AbuseFilter\FilterLookup
 */
class FilterLookupTest extends MediaWikiIntegrationTestCase {
	use FilterFromSpecsTestTrait;

	private const string FIXED_TIMESTAMP = '20260101000000';
	private const int NONEXISTING_FILTER_ID = 77;
	private const int NONEXISTING_HISTORY_ID = 777;

	/**
	 * @var array<int|string, Filter> Filters keyed by their test-specific keys
	 */
	private static array $filters = [];
	/**
	 * @var array<int|string, Filter[]> Previous revisions of each filter, newest first
	 */
	private static array $filterRevisions = [];

	private function initializeAbuseFilterConfig(): void {
		$allActionNames = [
			'throttle',
			'warn',
			'disallow',
			'blockautopromote',
			'block',
			'rangeblock',
			'degroup',
			'tag',
		];
		$this->overrideConfigValues( [
			'AbuseFilterActions' => array_fill_keys( $allActionNames, true ),
			'AbuseFilterLocallyDisabledGlobalActions' => array_fill_keys( $allActionNames, false ),
			'AbuseFilterValidGroups' => [ 'default', 'custom' ],
			'AbuseFilterCentralDB' => null,
			'AbuseFilterIsCentral' => false,
		] );

		// Use a fixed time because ::assertFiltersSame compares af_timestamp fields
		ConvertibleTimestamp::setFakeTime( self::FIXED_TIMESTAMP );
	}

	protected function setUp(): void {
		parent::setUp();
		$this->initializeAbuseFilterConfig();
	}

	public function addDBDataOnce(): void {
		$this->initializeAbuseFilterConfig();
		$this->configureCentralDB( true, true );

		$specs = [
			1 => [
				'id' => 1,
				'name' => 'Local public filter with no consequences',
				'rules' => '1 = 0',
				'privacy' => Flags::FILTER_PUBLIC,
				'group' => 'default',
			],
			2 => [
				'id' => 2,
				'name' => 'Local private filter with the blockautopromote and disallow consequences',
				'rules' => '1 = 0',
				'privacy' => Flags::FILTER_HIDDEN,
				'group' => 'default',
				'actions' => [
					'blockautopromote' => [],
					'disallow' => [ 'abusefilter-disallowed' ],
				],
			],
			3 => [
				'id' => 3,
				'name' => 'Local public filter in a custom group',
				'rules' => '1 = 0',
				'privacy' => Flags::FILTER_PUBLIC,
				'group' => 'custom',
			],
			'global-4' => [
				'id' => 4,
				'name' => 'Global public filter with no consequences',
				'rules' => '1 = 0',
				'privacy' => Flags::FILTER_PUBLIC,
				'global' => 1,
				'group' => 'default',
			],
			'global-5' => [
				'id' => 5,
				'name' => 'Global private filter with the blockautopromote and disallow consequences',
				'rules' => '1 = 0',
				'privacy' => Flags::FILTER_HIDDEN,
				'global' => 1,
				'group' => 'default',
				'actions' => [
					'blockautopromote' => [],
					'disallow' => [ 'abusefilter-disallowed' ],
				],
			],
			'global-6' => [
				'id' => 6,
				'name' => 'Global filter in a custom group',
				'rules' => '1 = 0',
				'privacy' => Flags::FILTER_PUBLIC,
				'global' => 1,
				'group' => 'custom',
			],
		];

		$filterStore = AbuseFilterServices::getFilterStore();
		$authority = new UltimateAuthority( $this->getTestSysop()->getUser() );
		$baseFilter = MutableFilter::newDefault();

		foreach ( $specs as $key => $filterSpecs ) {
			$filterSpecs += [ 'lastEditTimestamp' => self::FIXED_TIMESTAMP ];
			$filter = self::$filters[$key] = $this->getFilterFromSpecs( $filterSpecs );
			self::$filterRevisions[$key] = [];

			// Save both local and global filters in the local DB. The tests simulate a wiki farm
			// by switching $wgAbuseFilterCentralDB on and off, relying on FilterLookup to use
			// CentralDBManager for global filters and IConnectionProvider for local filters.
			$this->assertStatusGood( $filterStore->saveFilter( $authority, null, $filter, $baseFilter ) );
		}
	}

	/**
	 * @param bool $enableCentralDB Whether to configure `$wgAbuseFilterCentralDB`
	 * @param bool|null $isCentral The value for `$wgAbuseFilterIsCentral`; defaults to `$enableCentralDB`
	 */
	private function configureCentralDB( bool $enableCentralDB = false, ?bool $isCentral = null ): void {
		$this->overrideConfigValues( [
			'AbuseFilterCentralDB' => $enableCentralDB ? $this->getConfVar( MainConfigNames::DBname ) : null,
			'AbuseFilterIsCentral' => $isCentral ?? $enableCentralDB,
		] );
	}

	/**
	 * @param bool $enableCentralDB Whether to configure `$wgAbuseFilterCentralDB`
	 * @param bool|null $isCentral The value for `$wgAbuseFilterIsCentral`; defaults to `$enableCentralDB`
	 */
	private function getFilterLookup( bool $enableCentralDB = false, ?bool $isCentral = null ): FilterLookup {
		$this->configureCentralDB( $enableCentralDB, $isCentral );
		return $this->getServiceContainer()->get( FilterLookup::SERVICE_NAME );
	}

	private function assertFiltersSame( AbstractFilter $expected, AbstractFilter $actual ): void {
		static $dummyFilter = MutableFilter::newDefault();

		$filterStore = TestingAccessWrapper::newFromObject( AbuseFilterServices::getFilterStore() );
		$expectedRow = $filterStore->filterToDatabaseRow( $expected, $dummyFilter );
		$actualRow = $filterStore->filterToDatabaseRow( $actual, $dummyFilter );
		// af_hit_count is null when creating a new filter
		$expectedRow['af_hit_count'] ??= 0;
		$actualRow['af_hit_count'] ??= 0;

		$this->assertSame( $expectedRow, $actualRow, 'Filters diverge' );
		$this->assertSame( $expected->getActions(), $actual->getActions(), 'Filter actions diverge' );
	}

	/**
	 * Creates a new revision of the given filter.
	 *
	 * This subtly updates the filter by appending "cmt" to its comments.
	 *
	 * @param string $filterKey A key in `self::$filters`
	 * @return Filter The updated filter
	 */
	private function addFilterRevision( string $filterKey ): Filter {
		$oldFilter = self::$filters[$filterKey];
		$newFilter = MutableFilter::newFromParentFilter( $oldFilter );
		$newFilter->setComments( $oldFilter->getComments() . 'cmt' );

		$overriddenConfig = null;
		if ( $newFilter->isGlobal() ) {
			// Temporarily configure this wiki as the central wiki to save global filters
			$overriddenConfig = [
				'AbuseFilterCentralDB' => $this->getConfVar( 'AbuseFilterCentralDB' ),
				'AbuseFilterIsCentral' => $this->getConfVar( 'AbuseFilterIsCentral' ),
			];
			$this->configureCentralDB( true, true );
		}

		$filterStore = AbuseFilterServices::getFilterStore();
		$authority = new UltimateAuthority( $this->getTestSysop()->getUser() );
		$this->assertStatusGood( $filterStore->saveFilter(
			$authority, $oldFilter->getID(), $newFilter, $oldFilter
		) );

		if ( $overriddenConfig !== null ) {
			$this->overrideConfigValues( $overriddenConfig );
		}

		array_unshift( self::$filterRevisions[$filterKey], $oldFilter );
		self::$filters[$filterKey] = $newFilter;

		return self::$filters[$filterKey];
	}

	public static function provideLocalAndGlobalFilters(): Generator {
		yield 'local filter' => [ 1, false ];
		yield 'global filter' => [ 4, true ];
	}

	/**
	 * @dataProvider provideGetFilter
	 */
	public function testGetFilter( int $filterId, bool $global, ?string $expectedError = null ): void {
		if ( $expectedError !== null ) {
			$this->expectException( $expectedError );
		}
		$filter = $this->getFilterLookup( $global )->getFilter( $filterId, $global );
		$filterKey = GlobalNameUtils::buildGlobalName( $filterId, $global );
		$this->assertFiltersSame( self::$filters[$filterKey], $filter );
		$this->assertInstanceOf( ExistingFilter::class, $filter );
	}

	public static function provideGetFilter(): Generator {
		yield from self::provideLocalAndGlobalFilters();
		yield 'local filter with consequences' => [ 2, false ];
		yield 'global filter with consequences' => [ 5, true ];
		yield 'non-existing local filter' => [ self::NONEXISTING_FILTER_ID, false, FilterNotFoundException::class ];
		yield 'non-existing global filter' => [ self::NONEXISTING_FILTER_ID, true, FilterNotFoundException::class ];
	}

	/**
	 * @dataProvider provideLocalAndGlobalFilters
	 */
	public function testGetFilterUsesCache( int $filterId, bool $global ): void {
		$filterKey = GlobalNameUtils::buildGlobalName( $filterId, $global );
		$oldFilter = self::$filters[$filterKey];

		// Cache the filter
		$filterLookup = $this->getFilterLookup( $global );
		$filterLookup->getFilter( $filterId, $global );

		$newFilter = $this->addFilterRevision( $filterKey );

		$this->assertFiltersSame(
			$oldFilter,
			$filterLookup->getFilter( $filterId, $global, IDBAccessObject::READ_NORMAL ),
		);
		$this->assertFiltersSame(
			$newFilter,
			$filterLookup->getFilter( $filterId, $global, IDBAccessObject::READ_LATEST ),
		);
	}

	public function testGetFilterGlobalDisabled(): void {
		$this->expectException( CentralDBNotAvailableException::class );
		$this->getFilterLookup( false )->getFilter( 4, true );
	}

	/**
	 * @dataProvider provideGetFiltersBatch
	 */
	public function testGetFiltersBatch( bool $enableCentralDB, array $filterIds, array $expected ): void {
		$filterLookup = $this->getFilterLookup( $enableCentralDB );
		$filters = $filterLookup->getFiltersBatch( $filterIds );
		$classMap = array_map( static fn ( $val ) => get_class( $val ), $filters );
		$this->assertSame( $expected, $classMap );

		foreach ( $filters as $filterKey => $filter ) {
			if ( $filter instanceof ExistingFilter ) {
				$this->assertFiltersSame( self::$filters[$filterKey], $filter );
			}
		}

		// A second call should return the same filter instances
		$cachedFilters = $filterLookup->getFiltersBatch( $filterIds );
		$this->assertSame( array_keys( $filters ), array_keys( $cachedFilters ) );

		foreach ( $cachedFilters as $filterKey => $filter ) {
			if ( $filter instanceof ExistingFilter ) {
				// Same object reference
				$this->assertSame( $filters[$filterKey], $filter );
			} else {
				// Exceptions are not cached
				$this->assertNotSame( $filters[$filterKey], $filter );
			}
		}

		$latest = $filterLookup->getFiltersBatch( $filterIds, IDBAccessObject::READ_LATEST );
		$this->assertSame( array_keys( $filters ), array_keys( $latest ) );

		foreach ( $latest as $key => $filter ) {
			if ( !( $filter instanceof ExistingFilter ) ) {
				continue;
			}
			$this->assertNotSame( $cachedFilters[$key], $filter );
			$this->assertFiltersSame( self::$filters[$key], $filter );
		}
	}

	public static function provideGetFiltersBatch(): Generator {
		$filterIds = [
			1, '2', 'global-5', [ 3, false ], [ 6, true ], 'global-not-a-number', 999, 'global-999',
			// Duplicates
			'1', [ 5, true ],
		];

		yield 'central DB enabled' => [
			'enableCentralDB' => true,
			'filterIds' => $filterIds,
			'expected' => [
				1 => ExistingFilter::class,
				2 => ExistingFilter::class,
				'global-5' => ExistingFilter::class,
				3 => ExistingFilter::class,
				'global-6' => ExistingFilter::class,
				'global-not-a-number' => InvalidArgumentException::class,
				999 => FilterNotFoundException::class,
				'global-999' => FilterNotFoundException::class,
			],
		];
		yield 'central DB disabled' => [
			'enableCentralDB' => false,
			'filterIds' => $filterIds,
			'expected' => [
				1 => ExistingFilter::class,
				2 => ExistingFilter::class,
				'global-5' => CentralDBNotAvailableException::class,
				3 => ExistingFilter::class,
				'global-6' => CentralDBNotAvailableException::class,
				'global-not-a-number' => InvalidArgumentException::class,
				999 => FilterNotFoundException::class,
				'global-999' => CentralDBNotAvailableException::class,
			],
		];

		// Empty arrays shouldn't be passed to SelectQueryBuilder::where
		$filterIds = [ 1, 2, 3 ];
		yield 'local filters only' => [
			'enableCentralDB' => false,
			'filterIds' => $filterIds,
			'expected' => array_fill_keys( $filterIds, ExistingFilter::class ),
		];

		$filterIds = [ 'global-4', 'global-5', 'global-6' ];
		yield 'global filters only' => [
			'enableCentralDB' => true,
			'filterIds' => $filterIds,
			'expected' => array_fill_keys( $filterIds, ExistingFilter::class ),
		];
	}

	/**
	 * @dataProvider provideGetAllActiveFiltersInGroup
	 */
	public function testGetAllActiveFiltersInGroup( bool $global, bool $isCentral = false ): void {
		$filterLookup = $this->getFilterLookup( $global, $isCentral );
		$filters = $filterLookup->getAllActiveFiltersInGroup( 'custom', $global );
		$cacheTs = microtime( true );

		if ( !$global ) {
			// On the central wiki, global filters are returned alongside local filters.
			// On a non-central wiki, global filters are fetched separately by calling this method
			// with $global set to true.
			$this->assertCount( 2, $filters );
			$this->assertArrayHasKey( 3, $filters );
			$this->assertFiltersSame( self::$filters[3], $filters[3] );
			$this->assertArrayHasKey( 6, $filters );
			$this->assertFiltersSame( self::$filters['global-6'], $filters[6] );
		} else {
			$this->assertCount( 1, $filters );
			$this->assertArrayHasKey( 'global-6', $filters );
			$this->assertFiltersSame( self::$filters['global-6'], $filters['global-6'] );
		}
		foreach ( $filters as $filter ) {
			$this->assertInstanceOf( ExistingFilter::class, $filter );
		}

		$wanCache = TestingAccessWrapper::newFromObject( $filterLookup )->wanCache;
		$this->assertInstanceOf( WANObjectCache::class, $wanCache );
		$cacheKeys = [
			'local' => $wanCache->makeKey( 'abusefilter-rules', 'custom' ),
			'global' => $wanCache->makeGlobalKey(
				'abusefilter-rules', $this->getConfVar( MainConfigNames::DBname ), 'custom'
			),
		];
		if ( $global && $isCentral ) {
			$this->assertNotFalse( $wanCache->get( $cacheKeys['local'] ) );
			$this->assertFalse( $wanCache->get( $cacheKeys['global'] ) );
		} elseif ( $global ) {
			$this->assertFalse( $wanCache->get( $cacheKeys['local'] ) );
			$this->assertNotFalse( $wanCache->get( $cacheKeys['global'] ) );
		} else {
			$this->assertFalse( $wanCache->get( $cacheKeys['local'] ) );
			$this->assertFalse( $wanCache->get( $cacheKeys['global'] ) );
			return;
		}

		$filterLookup->clearLocalCache();
		$filterLookup->purgeGroupWANCache( 'custom' );
		$fakeTime = $cacheTs + $wanCache::HOLDOFF_TTL;
		$wanCache->setMockTime( $fakeTime );
		$purgedFilters = $filterLookup->getAllActiveFiltersInGroup( 'custom', $global );

		foreach ( $purgedFilters as $key => $purgedFilter ) {
			$this->assertNotSame( $purgedFilter, $filters[$key] );
			$this->assertFiltersSame( $purgedFilter, $filters[$key] );
		}
	}

	public static function provideGetAllActiveFiltersInGroup(): array {
		return [
			'local' => [ false ],
			'global, not central wiki' => [ true, false ],
			'global, central wiki' => [ true, true ],
		];
	}

	/**
	 * @return int[] Filter version IDs in descending order
	 */
	private function getFilterVersions( int $filterId ): array {
		$builder = $this->getDb()->newSelectQueryBuilder();
		$versionIds = $builder
			->field( 'afh_id' )
			->table( 'abuse_filter_history' )
			->where( [ 'afh_filter' => $filterId ] )
			->orderBy( 'afh_id', $builder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchFieldValues();

		// The filter should have two or more revisions when this method is used
		$this->assertGreaterThanOrEqual( 2, count( $versionIds ) );

		return array_map( static fn ( $id ) => (int)$id, $versionIds );
	}

	/**
	 * @dataProvider provideLocalAndGlobalFilters
	 */
	public function testGetFilterVersion( int $filterId, bool $global ): void {
		$filterKey = GlobalNameUtils::buildGlobalName( $filterId, $global );
		if ( self::$filterRevisions[$filterKey] === [] ) {
			$this->addFilterRevision( $filterKey );
		}

		[ , $version ] = $this->getFilterVersions( $filterId );
		$historyFilter = $this->getFilterLookup( $global )->getFilterVersion( $version, $filterId );

		$this->assertFiltersSame( self::$filterRevisions[$filterKey][0], $historyFilter );
		$this->assertInstanceOf( HistoryFilter::class, $historyFilter );
	}

	/**
	 * @dataProvider provideLocalAndGlobalFilters
	 */
	public function testGetFilterVersionThrowsNonexistingHistoryID( int $_, bool $global ): void {
		$this->expectException( FilterVersionNotFoundException::class );
		$this->getFilterLookup( $global )->getFilterVersion( self::NONEXISTING_HISTORY_ID, 1 );
	}

	/**
	 * @dataProvider provideLocalAndGlobalFilters
	 */
	public function testGetFilterVersionThrowsNonexistingFilterID( int $_, bool $global ): void {
		$this->expectException( FilterVersionNotFoundException::class );
		$this->getFilterLookup( $global )->getFilterVersion( 1, self::NONEXISTING_FILTER_ID );
	}

	/**
	 * @dataProvider provideLocalAndGlobalFilters
	 */
	public function testGetFilterVersionUsesCache( int $filterId, bool $global ): void {
		$filterKey = GlobalNameUtils::buildGlobalName( $filterId, $global );
		if ( self::$filterRevisions[$filterKey] === [] ) {
			$this->addFilterRevision( $filterKey );
		}

		$filterLookup = $this->getFilterLookup( $global );
		[ , $version ] = $this->getFilterVersions( $filterId );

		// Same object reference
		$firstCall = $filterLookup->getFilterVersion( $version, $filterId );
		$secondCall = $filterLookup->getFilterVersion( $version, $filterId );
		$this->assertSame( $firstCall, $secondCall );

		$thirdCall = $filterLookup->getFilterVersion( $version, $filterId, IDBAccessObject::READ_LATEST );
		$this->assertNotSame( $firstCall, $thirdCall );
		$this->assertFiltersSame( $firstCall, $thirdCall );
	}

	public function testGetLastHistoryVersion(): void {
		$filterId = 1;
		$historyFilter = $this->getFilterLookup()->getLastHistoryVersion( $filterId );

		$this->assertFiltersSame( self::$filters[$filterId], $historyFilter );
		$this->assertInstanceOf( HistoryFilter::class, $historyFilter );
	}

	public function testGetLastHistoryVersionThrows(): void {
		$this->expectException( FilterNotFoundException::class );
		$this->getFilterLookup()->getLastHistoryVersion( self::NONEXISTING_FILTER_ID );
	}

	public function testGetLastHistoryVersionUsesCache(): void {
		$filterId = 1;
		$filterLookup = $this->getFilterLookup();

		// Same object reference
		$firstCall = $filterLookup->getLastHistoryVersion( $filterId );
		$secondCall = $filterLookup->getLastHistoryVersion( $filterId );
		$this->assertSame( $firstCall, $secondCall );
	}

	/**
	 * @dataProvider provideGetClosestVersion
	 */
	public function testGetClosestVersion( string $dir ): void {
		$filterId = 1;
		while ( count( self::$filterRevisions[$filterId] ) < 3 ) {
			// Create at least 3 versions
			$this->addFilterRevision( (string)$filterId );
		}

		[ $vNext, $vAnchor, $vPrev ] = $this->getFilterVersions( $filterId );
		$historyFilter = $this->getFilterLookup()->getClosestVersion( $vAnchor, $filterId, $dir );

		if ( $dir === FilterLookup::DIR_NEXT ) {
			$this->assertFiltersSame( self::$filters[$filterId], $historyFilter );
			$this->assertSame( $vNext, $historyFilter->getHistoryID() );
		} else {
			$this->assertFiltersSame( self::$filterRevisions[$filterId][1], $historyFilter );
			$this->assertSame( $vPrev, $historyFilter->getHistoryID() );
		}
	}

	/**
	 * @dataProvider provideGetClosestVersion
	 */
	public function testGetClosestVersionUsesCache( string $dir ): void {
		$filterId = 1;
		while ( count( self::$filterRevisions[$filterId] ) < 3 ) {
			// Create at least 3 versions
			$this->addFilterRevision( (string)$filterId );
		}

		[ $vNext, $vAnchor, $vPrev ] = $this->getFilterVersions( $filterId );
		$filterLookup = $this->getFilterLookup();

		// Same object reference
		$firstCall = $filterLookup->getClosestVersion( $vAnchor, $filterId, $dir );
		$secondCall = $filterLookup->getClosestVersion( $vAnchor, $filterId, $dir );
		$this->assertSame( $firstCall, $secondCall );
	}

	/**
	 * @dataProvider provideGetClosestVersion
	 */
	public function testGetClosestVersionThrows( string $dir ): void {
		$filterId = 1;
		$historyId = $dir === FilterLookup::DIR_NEXT ? self::NONEXISTING_HISTORY_ID : 0;
		$this->expectException( ClosestFilterVersionNotFoundException::class );
		$this->getFilterLookup()->getClosestVersion( $historyId, $filterId, $dir );
	}

	public static function provideGetClosestVersion(): array {
		return [
			'DIR_PREV' => [ FilterLookup::DIR_PREV ],
			'DIR_NEXT' => [ FilterLookup::DIR_NEXT ],
		];
	}

	public function testGetFirstFilterVersionID(): void {
		$filterId = 1;
		if ( self::$filterRevisions[$filterId] === [] ) {
			$this->addFilterRevision( (string)$filterId );
		}

		$versions = $this->getFilterVersions( $filterId );
		$vOldest = $versions[ count( $versions ) - 1 ];

		$this->assertSame( $vOldest, $this->getFilterLookup()->getFirstFilterVersionID( $filterId ) );
	}

	// Cache usage of ::getFirstFilterVersionID is tested in unit tests

	public function testGetFirstFilterVersionIDThrows(): void {
		$this->expectException( FilterNotFoundException::class );
		$this->getFilterLookup()->getFirstFilterVersionID( self::NONEXISTING_FILTER_ID );
	}
}
