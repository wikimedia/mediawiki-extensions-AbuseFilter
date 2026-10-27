<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\Hooks;

use MediaWiki\Content\Content;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\Consequences\Consequence\Warn;
use MediaWiki\Extension\AbuseFilter\Consequences\Parameters;
use MediaWiki\Extension\AbuseFilter\Hooks\Handlers\ConfirmEditHandler;
use MediaWiki\Extension\ConfirmEdit\AbuseFilter\CaptchaConsequence;
use MediaWiki\Extension\ConfirmEdit\CaptchaTriggers;
use MediaWiki\Extension\ConfirmEdit\Services\CaptchaFactory;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\Hooks\Handlers\ConfirmEditHandler
 * @group Database
 */
class ConfirmEditHandlerTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
	}

	protected function tearDown(): void {
		if ( ExtensionRegistry::getInstance()->isLoaded( 'ConfirmEdit' ) ) {
			/** @var CaptchaFactory $captchaFactory */
			$captchaFactory = $this->getServiceContainer()->get( 'ConfirmEditCaptchaFactory' );
			$captchaFactory->unsetGlobalInstancesForTests();
		}
		parent::tearDown();
	}

	/** @dataProvider provideConfirmEditHookOrder */
	public function testOnEditFilterMergedContent( bool $confirmEditRanFirst ) {
		$this->clearHook( 'ConfirmEditBeforeForceShowCaptcha' );
		$this->overrideConfigValue(
			'CaptchaTriggers',
			[ 'edit' => [
				'trigger' => true,
				'class' => 'SimpleCaptcha',
			] ]
		);
		$this->editPage( 'Test', 'Foo' );
		/** @var CaptchaFactory $captchaFactory */
		$captchaFactory = $this->getServiceContainer()->get( 'ConfirmEditCaptchaFactory' );
		$captchaFactory->unsetGlobalInstancesForTests();
		$consequencesFactory = AbuseFilterServices::getConsequencesFactory( $this->getServiceContainer() );
		$confirmEditHandler = new ConfirmEditHandler(
			$consequencesFactory,
			$captchaFactory
		);
		$status = Status::newGood();
		$title = $this->getServiceContainer()->getTitleFactory()->newFromText( 'Test' );
		$context = RequestContext::getMain();
		$context->setTitle( $title );
		$confirmEditHandler->onEditFilterMergedContent(
			$context,
			$this->createMock( Content::class ),
			$status,
			'',
			$this->createMock( User::class ),
			false
		);
		$this->assertStatusGood( $status, 'The default is to not show a CAPTCHA' );

		$simpleCaptcha = $captchaFactory->getGlobalInstance( CaptchaTriggers::EDIT );
		if ( $confirmEditRanFirst ) {
			$simpleCaptcha->setEditFilterMergedContentHandlerInvoked();
		}
		$simpleCaptcha->setAction( CaptchaTriggers::EDIT );
		$parameters = $this->createMock( Parameters::class );
		$parameters->method( 'getAction' )->willReturn( 'edit' );

		$mockUserFactory = $this->createMock( UserFactory::class );
		$mockUser = $this->createMock( User::class );
		$mockUserFactory->method( 'newFromUserIdentity' )->willReturn( $mockUser );

		$captchaConsequence = new CaptchaConsequence(
			$parameters,
			$this->getServiceContainer()->getHookContainer(),
			$captchaFactory,
			$mockUserFactory,
		);
		$captchaConsequence->execute();
		$this->assertSame(
			$confirmEditRanFirst,
			$captchaFactory->getGlobalInstanceFromContext( $context )->editFilterMergedContentHandlerAlreadyInvoked()
		);
		$pendingWarning = $this->createMock( Warn::class );
		$pendingWarning->expects( $this->never() )->method( 'execute' );
		$consequencesFactory->deferWarningReset( $pendingWarning );
		$this->assertFalse( $confirmEditHandler->onEditFilterMergedContent(
			$context,
			$this->createMock( Content::class ),
			$status,
			'',
			$this->createMock( User::class ),
			false
		) );

		$this->assertStatusError( 'captcha-edit', $status );

		$request = new FauxRequest( [ 'captchaword' => '2' ], true );
		$context->setRequest( $request );
		$request->setVal( 'captchaid', $simpleCaptcha->storeCaptcha( [ 'question' => '1+1', 'answer' => '2' ] ) );
		$acknowledgedWarning = $this->createMock( Warn::class );
		$acknowledgedWarning->expects( $this->once() )->method( 'execute' )->willReturn( false );
		$consequencesFactory->deferWarningReset( $acknowledgedWarning );
		$status = Status::newGood();
		$this->assertTrue( $confirmEditHandler->onEditFilterMergedContent(
			$context,
			$this->createMock( Content::class ),
			$status,
			'',
			$this->createMock( User::class ),
			false
		) );
		$this->assertStatusGood( $status );
		$this->assertTrue( $simpleCaptcha->isCaptchaSolved() );
	}

	public static function provideConfirmEditHookOrder(): array {
		return [
			'ConfirmEdit runs first' => [ true ],
			'AbuseFilter runs first' => [ false ],
		];
	}
}
