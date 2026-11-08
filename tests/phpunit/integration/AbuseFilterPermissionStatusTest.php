<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration;

use LogicException;
use MediaWiki\Block\Block;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionStatus as AFPermissionStatus;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionStatus
 */
class AbuseFilterPermissionStatusTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setUserLang( 'qqx' );
	}

	public function testGetErrorListMessage(): void {
		$status = AFPermissionStatus::newFatal( 'test-error' );
		$status->setPermission( 'test-permission' );
		$status->setBlock( $this->createMock( Block::class ) );

		$this->assertSame(
			'(test-message: <ul>'
			. '<li>(test-error)</li>'
			. '<li>(permissionserrorstext-withaction-noreason: (action-test-permission))</li>'
			. '<li>(apierror-blocked)</li>'
			. '</ul>, 3)',
			$status->getErrorListMessage( 'test-message', RequestContext::getMain() )->escaped()
		);
	}

	public function testGetErrorListMessageThrowsWhenStatusIsGood(): void {
		$this->expectException( LogicException::class );
		AFPermissionStatus::newGood()->getErrorListMessage( 'test-message', RequestContext::getMain() );
	}
}
