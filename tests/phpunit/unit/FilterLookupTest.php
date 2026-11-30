<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Unit;

use MediaWiki\Extension\AbuseFilter\CentralDBManager;
use MediaWiki\Extension\AbuseFilter\Filter\ExistingFilter;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\HistoryFilter;
use MediaWiki\Extension\AbuseFilter\Filter\LastEditInfo;
use MediaWiki\Extension\AbuseFilter\Filter\Specs;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\User\UserIdentityValue;
use MediaWikiUnitTestCase;
use stdClass;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\FilterLookup
 */
class FilterLookupTest extends MediaWikiUnitTestCase {

	private const int NON_PUBLIC_FLAGS =
		Flags::FILTER_HIDDEN |
		Flags::FILTER_USES_PROTECTED_VARS |
		Flags::FILTER_SUPPRESSED;

	private function getFilterLookup(
		?IConnectionProvider $connectionProvider = null,
		?WANObjectCache $wanCache = null,
		?CentralDBManager $centralDBManager = null,
	): FilterLookup {
		return new FilterLookup(
			$connectionProvider ?? $this->createMock( IConnectionProvider::class ),
			// Cannot use mocks because final methods aren't mocked and they would error out
			$wanCache ?? new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ),
			$centralDBManager ?? $this->createMock( CentralDBManager::class ),
		);
	}

	public function testGetFirstFilterVersionIDUsesCache(): void {
		$historyId = 1234;
		$dbr = $this->createMock( IDatabase::class );
		$dbr->method( 'newSelectQueryBuilder' )->willReturnCallback( static fn () => new SelectQueryBuilder( $dbr ) );
		$dbr->expects( $this->once() )->method( 'selectField' )->willReturn( $historyId );

		$connProvider = $this->createMock( IConnectionProvider::class );
		$connProvider->method( 'getReplicaDatabase' )->willReturn( $dbr );

		$filterLookup = $this->getFilterLookup( connectionProvider: $connProvider );
		$filterId = 77;
		$this->assertSame( $historyId, $filterLookup->getFirstFilterVersionID( $filterId ) );
		$this->assertSame( $historyId, $filterLookup->getFirstFilterVersionID( $filterId ) );
	}

	/**
	 * @dataProvider provideFilterFromHistoryRow
	 */
	public function testFilterFromHistoryRow( stdClass $row, HistoryFilter $expected ): void {
		$actual = $this->getFilterLookup()->filterFromHistoryRow( $row );
		$this->assertInstanceOf( HistoryFilter::class, $actual );
		$this->assertEquals( $expected, $actual );
	}

	public static function provideFilterFromHistoryRow(): array {
		return [
			'basic history row' => [
				'row' => (object)[
					'afh_id' => '1',
					'afh_filter' => '1',
					'afh_user' => '1',
					'afh_user_text' => 'Admin',
					'afh_timestamp' => '20260101000000',
					'afh_pattern' => '1 = 0',
					'afh_comments' => 'comment',
					'afh_flags' => 'enabled',
					'afh_public_comments' => 'Filter',
					'afh_actions' => serialize( [
						'blockautopromote' => [],
						'disallow' => [ 'abusefilter-disallowed' ],
					] ),
					'afh_deleted' => '0',
					'afh_changed_fields' => 'af_public_comments,af_pattern,af_group,actions',
					'afh_group' => 'default',
				],
				'expected' => new HistoryFilter(
					new Specs( '1 = 0', 'comment', 'Filter', [ 'blockautopromote', 'disallow' ], 'default' ),
					new Flags( true, false, Flags::FILTER_PUBLIC, false ),
					[
						'blockautopromote' => [],
						'disallow' => [ 'abusefilter-disallowed' ],
					],
					new LastEditInfo(
						new UserIdentityValue( 1, 'Admin' ),
						'20260101000000'
					),
					1,
					1,
				),
			],
			'history row requiring sanitization' => [
				'row' => (object)[
					'afh_id' => '2',
					'afh_filter' => '2',
					'afh_user' => '1',
					'afh_user_text' => 'Admin',
					'afh_timestamp' => '20260101000000',
					'afh_pattern' => "\n\t    1 = 0    \t\n",
					'afh_comments' => 'comment',
					'afh_flags' => 'suppressed,hidden,protected,deleted,global',
					'afh_public_comments' => null,
					'afh_actions' => null,
					'afh_deleted' => '1',
					'afh_changed_fields' => 'af_public_comments,af_pattern,af_group,actions',
					'afh_group' => null,
				],
				'expected' => new HistoryFilter(
					new Specs( '1 = 0', 'comment', '', [], 'default' ),
					new Flags( false, true, self::NON_PUBLIC_FLAGS, true ),
					[],
					new LastEditInfo(
						new UserIdentityValue( 1, 'Admin' ),
						'20260101000000'
					),
					2,
					2,
				),
			],
		];
	}

	/**
	 * @dataProvider provideFilterFromRow
	 */
	public function testFilterFromRow( stdClass $row, array $actions, ExistingFilter $expected ): void {
		$actual = $this->getFilterLookup()->filterFromRow( $row, $actions );
		$this->assertInstanceOf( ExistingFilter::class, $actual );
		$this->assertEquals( $expected, $actual );
	}

	public static function provideFilterFromRow(): array {
		return [
			'basic row' => [
				'row' => (object)[
					'af_id' => '1',
					'af_pattern' => '1 = 0',
					'af_user' => '1',
					'af_user_text' => 'Admin',
					'af_timestamp' => '20260101000000',
					'af_enabled' => '1',
					'af_comments' => 'comment',
					'af_public_comments' => 'Filter',
					'af_hidden' => '0',
					'af_global' => '0',
					'af_hit_count' => '42',
					'af_throttled' => '1',
					'af_deleted' => '0',
					'af_actions' => 'blockautopromote,disallow',
					'af_group' => 'default',
				],
				'actions' => [
					'blockautopromote' => [],
					'disallow' => [ 'abusefilter-disallowed' ],
				],
				'expected' => new ExistingFilter(
					new Specs(
						'1 = 0',
						'comment',
						'Filter',
						[ 'blockautopromote', 'disallow' ],
						'default'
					),
					new Flags( true, false, Flags::FILTER_PUBLIC, false ),
					[
						'blockautopromote' => [],
						'disallow' => [ 'abusefilter-disallowed' ],
					],
					new LastEditInfo(
						new UserIdentityValue( 1, 'Admin' ),
						'20260101000000'
					),
					1,
					42,
					true
				),
			],
			'row requiring sanitization' => [
				'row' => (object)[
					'af_id' => '2',
					'af_pattern' => "\n\t    1 = 0    \t\n",
					'af_user' => '1',
					'af_user_text' => 'Admin',
					'af_timestamp' => '20260101000000',
					'af_enabled' => '0',
					'af_comments' => null,
					'af_public_comments' => null,
					'af_hidden' => (string)self::NON_PUBLIC_FLAGS,
					'af_global' => '1',
					'af_hit_count' => null,
					'af_throttled' => null,
					'af_deleted' => '1',
					'af_actions' => '',
					'af_group' => 'custom',
				],
				'actions' => [],
				'expected' => new ExistingFilter(
					new Specs( '1 = 0', '', '', [], 'custom' ),
					new Flags( false, true, self::NON_PUBLIC_FLAGS, true ),
					[],
					new LastEditInfo(
						new UserIdentityValue( 1, 'Admin' ),
						'20260101000000'
					),
					2,
					null,
					null
				),
			],
		];
	}
}
