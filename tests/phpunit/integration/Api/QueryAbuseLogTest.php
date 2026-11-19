<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\Api;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\Filter\Filter;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\LastEditInfo;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\Filter\Specs;
use MediaWiki\Extension\AbuseFilter\Pager\AbuseLogPager;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\User\ActorStore;
use MediaWiki\User\Options\StaticUserOptionsLookup;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\Api\QueryAbuseLog
 * @group medium
 * @group Database
 * @todo Extend this
 */
class QueryAbuseLogTest extends ApiTestCase {

	public function testConstruct() {
		$this->doApiRequest( [
			'action' => 'query',
			'list' => 'abuselog',
		] );
		$this->addToAssertionCount( 1 );
	}

	public function testProtectedVariableValueAccess() {
		// Add filter to query for
		$filter = [
			'id' => '1',
			'rules' => 'user_unnamed_ip = "1.2.3.4"',
			'name' => 'Filter with protected variables',
			'hidden' => Flags::FILTER_USES_PROTECTED_VARS,
			'user' => 0,
			'user_text' => 'FilterTester',
			'timestamp' => '20190826000000',
			'enabled' => 1,
			'comments' => '',
			'hit_count' => 0,
			'throttled' => 0,
			'deleted' => 0,
			'actions' => [],
			'global' => 0,
			'group' => 'default'
		];
		$this->createFilter( $filter );

		// Insert a hit on the filter
		$abuseFilterLoggerFactory = AbuseFilterServices::getAbuseLoggerFactory();
		$abuseFilterLoggerFactory->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$this->getTestUser()->getUser(),
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_unnamed_ip' => '1.2.3.4',
				'user_name' => 'User1',
			] )
		)->addLogEntries( [ 1 => [ 'warn' ] ] );
		$abuseFilterLoggerFactory->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$this->getTestUser()->getUser(),
			VariableHolder::newFromArray( [
				'action' => 'autocreateaccount',
				'user_unnamed_ip' => '1.2.3.4',
				'accountname' => 'User1',
			] )
		)->addLogEntries( [ 1 => [ 'warn' ] ] );

		// Update afl_ip to a known value that can be used when it's reconstructed in the variable holder
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'abuse_filter_log' )
			->set( [ 'afl_ip' => '1.2.3.4' ] )
			->where( [ 'afl_filter_id' => 1 ] )
			->caller( __METHOD__ )->execute();

		// Create the user to query for filters
		$user = new UserIdentityValue( 1, 'User1' );

		// Create an authority who can see protected variables but hasn't checked the preference
		$authorityCanViewProtectedVar = new SimpleAuthority(
			$user,
			[
				'abusefilter-log-detail',
				'abusefilter-view',
				'abusefilter-log',
				'abusefilter-privatedetails',
				'abusefilter-privatedetails-log',
				'abusefilter-view-private',
				'abusefilter-log-private',
				'abusefilter-hidden-log',
				'abusefilter-hide-log',
				'abusefilter-access-protected-vars'
			]
		);

		// Assert that the ip isn't visible in the result
		$result = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'abuselog',
			'aflprop' => 'details',
			'afldir' => 'older',
		], null, null, $authorityCanViewProtectedVar );
		$result = $result[0]['query']['abuselog'];
		foreach ( $result as $row ) {
			$this->assertSame( '', $row['details']['user_unnamed_ip'], 'IP is redacted' );
		}

		// Enable the preference for the user
		$userOptions = new StaticUserOptionsLookup(
			[
				'User1' => [
					'abusefilter-protected-vars-view-agreement' => 1
				]
			]
		);
		$this->setService( 'UserOptionsLookup', $userOptions );

		// Actor store needs to return a valid actor_id for the logs querying generates
		$actorStore = $this->createMock( ActorStore::class );
		$actorStore->method( 'acquireActorId' )->willReturn( 1 );
		$this->setService( 'ActorStore', $actorStore );

		// Assert that the ip is now visible
		$result = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'abuselog',
			'aflprop' => 'details',
			'afldir' => 'older',
		], null, null, $authorityCanViewProtectedVar );
		$result = $result[0]['query']['abuselog'];
		foreach ( $result as $row ) {
			$this->assertSame( '1.2.3.4', $row['details']['user_unnamed_ip'] );
			if ( isset( $row['details']['accountname'] ) ) {
				$this->assertSame( 'User1', $row['details']['accountname'] );
				$this->assertArrayNotHasKey( 'user_name', $row['details'] );
			} else {
				$this->assertSame( 'User1', $row['details']['user_name'] );
				$this->assertArrayNotHasKey( 'accountname', $row['details'] );
			}
		}
	}

	/**
	 * Creates a public filter (ID 1) and a protected filter (ID 2), and one hit on each.
	 */
	private function createPublicAndProtectedFilterHits(): void {
		$specs = [
			'rules' => 'true',
			'user' => 0,
			'user_text' => 'FilterTester',
			'timestamp' => '20190826000000',
			'enabled' => 1,
			'comments' => '',
			'hit_count' => 0,
			'throttled' => 0,
			'deleted' => 0,
			'actions' => [],
			'global' => 0,
			'group' => 'default'
		];
		$this->createFilter( [ 'id' => '1', 'name' => 'Public filter', 'hidden' => Flags::FILTER_PUBLIC ] + $specs );
		$this->createFilter( [
			'id' => '2',
			'name' => 'Protected filter',
			'hidden' => Flags::FILTER_USES_PROTECTED_VARS,
		] + $specs );

		AbuseFilterServices::getAbuseLoggerFactory()->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$this->getTestUser()->getUser(),
			VariableHolder::newFromArray( [ 'action' => 'edit', 'user_name' => 'User1' ] )
		)->addLogEntries( [ 1 => [ 'warn' ], 2 => [ 'warn' ] ] );
	}

	private function getLogViewer( bool $canViewProtectedVariables ): SimpleAuthority {
		$rights = [ 'abusefilter-log', 'abusefilter-log-detail' ];
		if ( $canViewProtectedVariables ) {
			$rights[] = 'abusefilter-access-protected-vars';
		}
		return new SimpleAuthority( new UserIdentityValue( 1, 'User1' ), $rights );
	}

	/**
	 * @dataProvider provideProps
	 */
	public function testProtectedFilterHitsHiddenWithoutAccess( string $props ) {
		$this->createPublicAndProtectedFilterHits();

		$result = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'abuselog',
			'aflprop' => $props,
		], null, null, $this->getLogViewer( false ) );
		$rows = $result[0]['query']['abuselog'];
		$this->assertCount( 1, $rows, 'Only the hit of the public filter is listed' );

		$result = $this->doApiRequest( [
			'action' => 'query',
			'list' => 'abuselog',
			'aflprop' => $props,
		], null, null, $this->getLogViewer( true ) );
		$this->assertCount( 2, $result[0]['query']['abuselog'], 'With access, both hits are listed' );
	}

	public static function provideProps(): array {
		return [
			'Without the filter name' => [ 'ids' ],
			'With the filter name' => [ 'ids|filter' ],
		];
	}

	/**
	 * Special:AbuseLog and Special:AbuseLog/<id> select their rows with the query of the pager.
	 *
	 * @covers \MediaWiki\Extension\AbuseFilter\Pager\AbuseLogPager::getQueryInfo
	 */
	public function testPagerQueryHidesProtectedFilterHitsWithoutAccess() {
		$this->createPublicAndProtectedFilterHits();

		foreach ( [ false => [ '1' ], true => [ '1', '2' ] ] as $canViewProtected => $expected ) {
			$context = new DerivativeContext( RequestContext::getMain() );
			$context->setAuthority( $this->getLogViewer( (bool)$canViewProtected ) );
			$services = $this->getServiceContainer();
			$pager = new AbuseLogPager(
				$context,
				$services->getLinkRenderer(),
				[],
				$services->getLinkBatchFactory(),
				$services->getPermissionManager(),
				AbuseFilterServices::getPermissionManager(),
				'AbuseLog'
			);
			$info = $pager->getQueryInfo();
			$ids = $this->getDb()->newSelectQueryBuilder()
				->tables( $info['tables'] )
				->fields( 'afl_filter_id' )
				->where( $info['conds'] )
				->joinConds( $info['join_conds'] )
				->orderBy( 'afl_filter_id' )
				->caller( __METHOD__ )
				->fetchFieldValues();
			$this->assertSame( $expected, array_map( 'strval', $ids ) );
		}
	}

	/**
	 * Adapted from FilterStoreTest->createFilter()
	 *
	 * @param array $row
	 */
	private function createFilter( array $row ): void {
		$row['timestamp'] = $this->getDb()->timestamp( $row['timestamp'] );
		$filter = $this->getFilterFromSpecs( $row );
		$oldFilter = MutableFilter::newDefault();
		// Use some black magic to bypass checks
		/** @var FilterStore $filterStore */
		$filterStore = TestingAccessWrapper::newFromObject( AbuseFilterServices::getFilterStore() );
		$row = $filterStore->filterToDatabaseRow( $filter, $oldFilter );
		$row['af_actor'] = $this->getServiceContainer()->getActorNormalization()->acquireActorId(
			$this->getTestUser()->getUserIdentity(),
			$this->getDb()
		);
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'abuse_filter' )
			->row( $row )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Adapted from FilterStoreTest->getFilterFromSpecs()
	 *
	 * @param array $filterSpecs
	 * @param array $actions
	 * @return Filter
	 */
	private function getFilterFromSpecs( array $filterSpecs, array $actions = [] ): Filter {
		return new Filter(
			new Specs(
				$filterSpecs['rules'],
				$filterSpecs['comments'],
				$filterSpecs['name'],
				array_keys( $filterSpecs['actions'] ),
				$filterSpecs['group']
			),
			new Flags(
				$filterSpecs['enabled'],
				$filterSpecs['deleted'],
				$filterSpecs['hidden'],
				$filterSpecs['global']
			),
			$actions,
			new LastEditInfo(
				$filterSpecs['user'],
				$filterSpecs['user_text'],
				$filterSpecs['timestamp']
			),
			$filterSpecs['id'],
			$filterSpecs['hit_count'],
			$filterSpecs['throttled']
		);
	}
}
