<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Unit;

use MediaWiki\Extension\AbuseFilter\EditStashCache;
use MediaWiki\Extension\AbuseFilter\KeywordsManager;
use MediaWiki\Extension\AbuseFilter\Parser\AFPData;
use MediaWiki\Extension\AbuseFilter\Variables\LazyLoadedVariable;
use MediaWiki\Extension\AbuseFilter\Variables\LazyVariableComputer;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Extension\AbuseFilter\Variables\VariablesManager;
use MediaWiki\Title\TitleValue;
use MediaWikiUnitTestCase;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Stats\StatsFactory;
use Wikimedia\Stats\UnitTestingHelper;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\EditStashCache
 */
class EditStashCacheTest extends MediaWikiUnitTestCase {

	private function getVariablesManager( ?LazyVariableComputer $lazyComputer = null ): VariablesManager {
		return new VariablesManager(
			$this->createMock( KeywordsManager::class ),
			$lazyComputer ?? $this->createMock( LazyVariableComputer::class )
		);
	}

	/**
	 * @return array{0:EditStashCache,1:UnitTestingHelper}
	 */
	private function newStashCache(
		BagOStuff $cache,
		LoggerInterface $logger,
		TitleValue $title,
		?LazyVariableComputer $lazyComputer = null
	): array {
		$statsHelper = StatsFactory::newUnitTestingHelper()->withComponent( 'AbuseFilter' );
		$stash = new EditStashCache(
			$cache,
			$statsHelper->getStatsFactory(),
			$this->getVariablesManager( $lazyComputer ),
			$logger,
			$title,
			'default'
		);
		return [ $stash, $statsHelper ];
	}

	public function testStore() {
		$title = new TitleValue( NS_MAIN, 'Some title' );
		$cache = $this->getMockBuilder( HashBagOStuff::class )
			->onlyMethods( [ 'set' ] )
			->getMock();
		$cache->expects( $this->once() )->method( 'set' );
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )
			->method( 'debug' )
			->willReturnCallback( function ( $msg, $args ) use ( $title ) {
				unset( $args['key'] );
				$this->assertSame( [ 'logtype' => 'store', 'target' => $title ], $args );
			} );
		[ $stash, $statsHelper ] = $this->newStashCache( $cache, $logger, $title );
		$vars = VariableHolder::newFromArray( [ 'page_title' => 'Title' ] );
		$data = [ 'foo' => 'bar' ];
		$stash->store( $vars, $data );
		$this->assertSame( 1, $statsHelper->count( 'check_stash_total{result="store"}' ) );
	}

	public static function provideRoundTrip() {
		$simple = [ 'page_title' => 'Title', 'new_wikitext' => 'Foo Bar' ];
		yield 'simple' => [ $simple, $simple ];
		yield 'noisy' => [
			$simple + [ 'user_age' => 100 ],
			$simple + [ 'user_age' => 200 ],
		];
		$reverse = [
			'new_wikitext' => $simple['new_wikitext'],
			'page_title' => $simple['page_title'],
		];
		yield 'different order' => [
			$reverse + [ 'page_age' => 100 ],
			$reverse + [ 'page_age' => 200 ],
		];
	}

	/**
	 * @dataProvider provideRoundTrip
	 */
	public function testRoundTrip( array $storeVars, array $seekVars ) {
		$title = new TitleValue( NS_MAIN, 'Some title' );
		$cache = new HashBagOStuff();
		$logger = $this->createMock( LoggerInterface::class );
		$storeLogged = false;
		$logger->expects( $this->exactly( 2 ) )
			->method( 'debug' )
			->willReturnCallback( function ( $msg, $args ) use ( $title, &$storeLogged ) {
				unset( $args['key'] );
				if ( !$storeLogged ) {
					$this->assertSame( [ 'logtype' => 'store', 'target' => $title ], $args );
					$storeLogged = true;
				} else {
					$this->assertSame( [ 'logtype' => 'hit', 'target' => $title ], $args );
				}
			} );
		[ $stash, $statsHelper ] = $this->newStashCache( $cache, $logger, $title );
		$storeHolder = VariableHolder::newFromArray( $storeVars );
		$data = [ 'foo' => 'bar' ];
		$stash->store( $storeHolder, $data );

		$seekHolder = VariableHolder::newFromArray( $seekVars );
		$value = $stash->seek( $seekHolder );
		$this->assertArrayEquals( $data, $value );
		$this->assertSame( 1, $statsHelper->count( 'check_stash_total{result="store"}' ) );
		$this->assertSame( 1, $statsHelper->count( 'check_stash_total{result="hit"}' ) );
	}

	public function testSeek_miss() {
		$title = new TitleValue( NS_MAIN, 'Some title' );
		$cache = new HashBagOStuff();
		$logger = $this->createMock( LoggerInterface::class );
		$logger->expects( $this->once() )
			->method( 'debug' )
			->willReturnCallback( function ( $msg, $args ) use ( $title ) {
				unset( $args['key'] );
				$this->assertSame( [ 'logtype' => 'miss', 'target' => $title ], $args );
			} );
		[ $stash, $statsHelper ] = $this->newStashCache( $cache, $logger, $title );
		$vars = VariableHolder::newFromArray( [ 'page_title' => 'Title' ] );
		$value = $stash->seek( $vars );
		$this->assertFalse( $value );
		$this->assertSame( 1, $statsHelper->count( 'check_stash_total{result="miss"}' ) );
	}

	/**
	 * @dataProvider provideLazyLoadedVariables
	 */
	public function testLazyLoadedVariables(
		bool $requestDependent,
		bool $computedForStash,
		string $stashValue,
		string $saveValue,
		bool $expectHit
	): void {
		// The variable should only be computed for the save if it is request dependent, and it was
		// computed when running the filters for the stashed edit
		$lazyComputer = $this->createMock( LazyVariableComputer::class );
		$lazyComputer->expects( $requestDependent && $computedForStash ? $this->once() : $this->never() )
			->method( 'compute' )
			->willReturnCallback(
				static fn ( LazyLoadedVariable $var ) => AFPData::newFromPHPVar( $var->getParameters()['value'] )
			);
		[ $stash, $statsHelper ] = $this->newStashCache(
			new HashBagOStuff(),
			$this->createMock( LoggerInterface::class ),
			new TitleValue( NS_MAIN, 'Some title' ),
			$lazyComputer
		);

		$stashHolder = VariableHolder::newFromArray( [ 'page_title' => 'Title' ] );
		$stashHolder->setLazyLoadVar( 'lazy_var', 'compute-lazy-var', [ 'value' => $stashValue ], $requestDependent );
		// Simulate running the filters for the stashed edit
		$evaluatedHolder = clone $stashHolder;
		if ( $computedForStash ) {
			$evaluatedHolder->setComputedLazyVar(
				'lazy_var',
				$stashHolder->getVarThrow( 'lazy_var' ),
				AFPData::newFromPHPVar( $stashValue )
			);
		}
		$data = [ 'foo' => 'bar' ];
		$stash->store( $stashHolder, $data, $evaluatedHolder );

		$saveHolder = VariableHolder::newFromArray( [ 'page_title' => 'Title' ] );
		$saveHolder->setLazyLoadVar( 'lazy_var', 'compute-lazy-var', [ 'value' => $saveValue ], $requestDependent );
		$value = $stash->seek( $saveHolder );

		if ( $expectHit ) {
			$this->assertArrayEquals( $data, $value );
			$this->assertSame( 1, $statsHelper->count( 'check_stash_total{result="hit"}' ) );
		} else {
			$this->assertFalse( $value );
			$this->assertSame( 1, $statsHelper->count( 'check_stash_total{result="miss"}' ) );
		}
	}

	public static function provideLazyLoadedVariables(): array {
		return [
			'Not request dependent, computed for stash, same value' => [
				'requestDependent' => false,
				'computedForStash' => true,
				'stashValue' => 'foo',
				'saveValue' => 'foo',
				'expectHit' => true,
			],
			'Not request dependent, computed for stash, different value' => [
				'requestDependent' => false,
				'computedForStash' => true,
				'stashValue' => 'foo',
				'saveValue' => 'bar',
				'expectHit' => true,
			],
			'Request dependent, not computed for stash, different value' => [
				'requestDependent' => true,
				'computedForStash' => false,
				'stashValue' => 'foo',
				'saveValue' => 'bar',
				'expectHit' => true,
			],
			'Request dependent, computed for stash, same value' => [
				'requestDependent' => true,
				'computedForStash' => true,
				'stashValue' => 'foo',
				'saveValue' => 'foo',
				'expectHit' => true,
			],
			'Request dependent, computed for stash, different value' => [
				'requestDependent' => true,
				'computedForStash' => true,
				'stashValue' => 'foo',
				'saveValue' => 'bar',
				'expectHit' => false,
			],
		];
	}
}
