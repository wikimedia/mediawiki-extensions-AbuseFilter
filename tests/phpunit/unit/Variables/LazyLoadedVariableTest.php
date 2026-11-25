<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Unit;

use MediaWiki\Extension\AbuseFilter\Variables\LazyLoadedVariable;
use MediaWikiUnitTestCase;

/**
 * @group Test
 * @group AbuseFilter
 * @covers \MediaWiki\Extension\AbuseFilter\Variables\LazyLoadedVariable
 */
class LazyLoadedVariableTest extends MediaWikiUnitTestCase {
	public function testGetters() {
		$method = 'magic';
		$params = [ 'foo', true, 1, null ];
		$obj = new LazyLoadedVariable( $method, $params );
		$this->assertSame( $method, $obj->getMethod(), 'method' );
		$this->assertSame( $params, $obj->getParameters(), 'params' );
		$this->assertFalse( $obj->isRequestDependent(), 'request dependent' );

		$obj = new LazyLoadedVariable( $method, $params, true );
		$this->assertTrue( $obj->isRequestDependent(), 'request dependent when set' );
	}
}
