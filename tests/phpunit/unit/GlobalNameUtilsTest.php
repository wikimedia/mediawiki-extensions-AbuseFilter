<?php

declare( strict_types=1 );

use MediaWiki\Extension\AbuseFilter\GlobalNameUtils;

/**
 * @group Test
 * @group AbuseFilter
 * @group AbuseFilterGeneric
 * @covers \MediaWiki\Extension\AbuseFilter\GlobalNameUtils
 */
class GlobalNameUtilsTest extends MediaWikiUnitTestCase {

	/**
	 * @dataProvider provideBuildGlobalName
	 */
	public function testBuildGlobalName( int $id, bool $global, string $expected ): void {
		$name = GlobalNameUtils::buildGlobalName( $id, $global );
		$filterDef = GlobalNameUtils::splitGlobalName( $name );
		$this->assertSame( $expected, $name );
		$this->assertSame( [ $id, $global ], $filterDef );
	}

	public static function provideBuildGlobalName(): array {
		return [
			[ 1, false, '1' ],
			[ 2, true, 'global-2' ],
		];
	}

	/**
	 * @param string $name The name of a filter
	 * @param array|null $expected If array, the expected result like [ id, isGlobal ].
	 *   If null it means that we're expecting an exception.
	 * @dataProvider provideGlobalNames
	 */
	public function testSplitGlobalName( $name, ?array $expected ): void {
		if ( $expected !== null ) {
			$actual = GlobalNameUtils::splitGlobalName( $name );
			$this->assertSame( $expected, $actual );
		} else {
			$this->expectException( InvalidArgumentException::class );
			GlobalNameUtils::splitGlobalName( $name );
		}
	}

	public static function provideGlobalNames(): array {
		return [
			[ '15', [ 15, false ] ],
			[ 15, [ 15, false ] ],
			[ '007', [ 7, false ] ],
			[ 'global-1', [ 1, true ] ],
			[ 'global-007', [ 7, true ] ],
			[ 'new', null ],
			[ true, null ],
			[ false, null ],
			[ "1\n", null ],
			[ "global-1\n", null ],
			[ 'global-15-global', null ],
			[ 0, null ],
			[ '0', null ],
			[ '00', null ],
			[ 'global-0', null ],
			[ 'global-00', null ],
			[ -1, null ],
			[ '-1', null ],
			[ 'global--1', null ],
			[ 1.1, null ],
			[ '1.1', null ],
			[ 'global-1.1', null ],
			[ 'global-', null ],
			[ 'global-lol', null ],
			[ '17,2', null ],
		];
	}
}
