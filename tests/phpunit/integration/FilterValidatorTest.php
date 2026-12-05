<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration;

use Generator;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionManager;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\FilterValidator;
use MediaWiki\Extension\AbuseFilter\Parser\RuleCheckerFactory;
use MediaWiki\Extension\AbuseFilter\Permissions\FilterAccessManager;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWikiIntegrationTestCase;

/**
 * @group Test
 * @group AbuseFilter
 * @group Database
 * @covers \MediaWiki\Extension\AbuseFilter\FilterValidator
 */
class FilterValidatorTest extends MediaWikiIntegrationTestCase {
	use FilterFromSpecsTestTrait;
	use MockAuthorityTrait;

	/**
	 * @todo Make this a unit test once static methods in ChangeTags are moved to a service
	 * @param string[] $tags
	 * @param string|null $expected
	 * @dataProvider provideAllTags
	 */
	public function testCheckAllTags( array $tags, ?string $expected ) {
		$validator = new FilterValidator(
			AbuseFilterServices::getChangeTagValidator(),
			$this->createMock( FilterAccessManager::class ),
			$this->createMock( MessageLocalizer::class ),
			$this->createMock( RuleCheckerFactory::class ),
			$this->createMock( AbuseFilterPermissionManager::class ),
			new ServiceOptions(
				FilterValidator::CONSTRUCTOR_OPTIONS,
				[
					'AbuseFilterValidGroups' => [ 'default' ],
				]
			)
		);

		$status = $validator->checkAllTags( $tags );
		$actualError = $status->isGood() ? null : $status->getMessages()[0]->getKey();
		$this->assertSame( $expected, $actualError );
	}

	public static function provideAllTags() {
		$invalidTags = [
			'a|b',
			'mw-undo',
			'abusefilter-condition-limit',
			'valid_tag',
		];
		$firstTagError = 'tags-create-invalid-chars';
		yield 'invalid' => [ $invalidTags, $firstTagError ];

		yield 'valid' => [ [ 'fooooobar', 'foooobaz' ], null ];
	}

	/**
	 * @param bool|null $blocked Whether the authority is subject to a sitewide block:
	 *   - `true`: Sitewide-blocked
	 *   - `false`: Partially blocked
	 *   - `null`: Not blocked
	 * @param string[] $rights
	 * @return Authority
	 */
	private function mockAuthorityWithOptionalBlockAndPermissions( ?bool $blocked, array $rights ): Authority {
		if ( $blocked === null ) {
			return $this->mockRegisteredAuthorityWithPermissions( $rights );
		}

		$block = $this->createMock( DatabaseBlock::class );
		$block->method( 'isSitewide' )->willReturn( $blocked );

		return $this->mockUserAuthorityWithBlock(
			$this->mockRegisteredNullAuthority()->getUser(),
			$block,
			$rights
		);
	}

	/**
	 * @dataProvider provideCheckEditPermissions
	 */
	public function testCheckEditPermissions(
		?bool $blocked, array $rights,
		array $newFilterSpecs, array $oldFilterSpecs,
		array $expectedErrors = [],
	): void {
		$this->setUserLang( 'qqx' );

		$status = AbuseFilterServices::getFilterValidator()->checkEditPermissions(
			$this->mockAuthorityWithOptionalBlockAndPermissions( $blocked, $rights ),
			$this->getFilterFromSpecs( $newFilterSpecs + [ 'id' => 999, 'comments' => 'cc' ] ),
			$this->getFilterFromSpecs( $oldFilterSpecs + [ 'id' => 999, 'comments' => 'c' ] ),
		);

		if ( $expectedErrors !== [] ) {
			$this->assertStatusError( 'abusefilter-error-cannot-save', $status );
			$errorDetails = $status->getMessages()[0]->getParams()[0]->getValue();
			foreach ( $expectedErrors as $error ) {
				$this->assertStringContainsString( $error, $errorDetails );
			}
		} else {
			$this->assertStatusGood( $status );
		}
	}

	public static function provideCheckEditPermissions(): Generator {
		$view = [ 'abusefilter-view' ];
		$viewEdit = array_merge( $view, [ 'abusefilter-modify' ] );
		$templateSpecs = [
			'global' => [ 'global' => 1 ],
			'restricted' => [ 'actions' => [ 'degroup' => [] ] ],
			'suppressed' => [ 'privacy' => Flags::FILTER_SUPPRESSED ],
		];
		$permError = 'permissionserrorstext-withaction-noreason';

		yield 'does not have abusefilter-view' => [
			'blocked' => true,
			'rights' => [],
			'newFilterSpecs' => [],
			'oldFilterSpecs' => [],
			'expectedErrors' => [ "($permError: (action-abusefilter-view))" ],
		];
		yield 'does not have abusefilter-modify' => [
			'blocked' => true,
			'rights' => $view,
			'newFilterSpecs' => [],
			'oldFilterSpecs' => [],
			'expectedErrors' => [ "($permError: (action-abusefilter-modify))" ],
		];
		yield 'has abusefilter-modify' => [
			'blocked' => null,
			'rights' => $viewEdit,
			'newFilterSpecs' => [],
			'oldFilterSpecs' => [],
			'expectedErrors' => [],
		];

		foreach ( [ true, false ] as $applySpecsToNewFilter ) {
			if ( $applySpecsToNewFilter ) {
				$specs = [
					'newFilterSpecs' => $templateSpecs['global'],
					'oldFilterSpecs' => [],
				];
				$specsDesc = 'new filter is global';
			} else {
				$specs = [
					'newFilterSpecs' => [],
					'oldFilterSpecs' => $templateSpecs['global'],
				];
				$specsDesc = 'old filter is global';
			}
			yield "$specsDesc, does not have abusefilter-modify-global" => [
				'blocked' => null,
				'rights' => $viewEdit,
				...$specs,
				'expectedErrors' => [ "($permError: (action-abusefilter-modify-global))" ],
			];
			yield "$specsDesc, has abusefilter-modify-global" => [
				'blocked' => null,
				'rights' => array_merge( $viewEdit, [ 'abusefilter-modify-global' ] ),
				...$specs,
				'expectedErrors' => [],
			];

			if ( $applySpecsToNewFilter ) {
				$specs = [
					'newFilterSpecs' => $templateSpecs['restricted'],
					'oldFilterSpecs' => [],
				];
				$specsDesc = 'new filter is restricted';
			} else {
				$specs = [
					'newFilterSpecs' => [],
					'oldFilterSpecs' => $templateSpecs['restricted'],
				];
				$specsDesc = 'old filter is restricted';
			}
			yield "$specsDesc, does not have abusefilter-modify-restricted" => [
				'blocked' => null,
				'rights' => $viewEdit,
				...$specs,
				'expectedErrors' => [ "($permError: (action-abusefilter-modify-restricted))" ],
			];
			yield "$specsDesc, has abusefilter-modify-restricted" => [
				'blocked' => null,
				'rights' => array_merge( $viewEdit, [ 'abusefilter-modify-restricted' ] ),
				...$specs,
				'expectedErrors' => [],
			];

			if ( $applySpecsToNewFilter ) {
				$specs = [
					'newFilterSpecs' => $templateSpecs['suppressed'],
					'oldFilterSpecs' => [],
				];
				$specsDesc = 'new filter is suppressed';
			} else {
				$specs = [
					'newFilterSpecs' => [],
					'oldFilterSpecs' => $templateSpecs['suppressed'],
				];
				$specsDesc = 'old filter is suppressed';
			}
			yield "$specsDesc, does not have suppressrevision" => [
				'blocked' => null,
				'rights' => array_merge( $viewEdit, [ 'viewsuppressed' ] ),
				...$specs,
				'expectedErrors' => [ '(abusefilter-error-cannot-edit-suppressed)' ],
			];
			yield "$specsDesc, has suppressrevision" => [
				'blocked' => null,
				'rights' => array_merge( $viewEdit, [ 'viewsuppressed', 'suppressrevision' ] ),
				...$specs,
				'expectedErrors' => [],
			];
		}

		yield 'has edit rights, sitewide blocked' => [
			'blocked' => true,
			'rights' => $viewEdit,
			'newFilterSpecs' => [],
			'oldFilterSpecs' => [],
			'expectedErrors' => [ '(apierror-blocked)' ],
		];
		yield 'has edit rights, partially blocked' => [
			'blocked' => false,
			'rights' => $viewEdit,
			'newFilterSpecs' => [],
			'oldFilterSpecs' => [],
			'expectedErrors' => [],
		];
		yield 'old filter became protected, does not have abusefilter-access-protected-vars' => [
			'blocked' => null,
			'rights' => $viewEdit,
			'newFilterSpecs' => [ 'privacy' => Flags::FILTER_USES_PROTECTED_VARS ],
			'oldFilterSpecs' => [
				'privacy' => Flags::FILTER_USES_PROTECTED_VARS,
				'rules' => 'user_unnamed_ip = "1.2.3.4"',
			],
			'expectedErrors' => [ "($permError: (action-abusefilter-access-protected-vars))" ],
		];

		// Errors for the new filter are prioritized
		yield 'new filter is global, old filter is suppressed, user can edit neither' => [
			'blocked' => null,
			'rights' => $viewEdit,
			'newFilterSpecs' => $templateSpecs['global'],
			'oldFilterSpecs' => $templateSpecs['suppressed'],
			'expectedErrors' => [ "($permError: (action-abusefilter-modify-global))" ],
		];
		yield 'new filter is suppressed, old filter is global, user can edit neither' => [
			'blocked' => null,
			'rights' => $viewEdit,
			'newFilterSpecs' => $templateSpecs['suppressed'],
			'oldFilterSpecs' => $templateSpecs['global'],
			'expectedErrors' => [ '(abusefilter-error-cannot-edit-suppressed)' ],
		];
	}

	public function testCheckAllReturnsEditPermissionError(): void {
		$status = AbuseFilterServices::getFilterValidator()->checkAll(
			$this->getFilterFromSpecs( [ 'id' => 999, 'actions' => [ 'degroup' => [] ] ] ),
			$this->getFilterFromSpecs( [ 'id' => 999 ] ),
			$this->mockRegisteredAuthorityWithPermissions( [ 'abusefilter-view', 'abusefilter-modify' ] )
		);
		$this->assertStatusError( 'abusefilter-error-cannot-save', $status );
	}
}
