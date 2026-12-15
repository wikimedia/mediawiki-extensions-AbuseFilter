<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\View;

use AbuseFilterAuthorityTrait;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionStatus as AFPermissionStatus;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\Filter\Filter;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\ServiceNames;
use MediaWiki\Extension\AbuseFilter\Special\SpecialAbuseFilter;
use MediaWiki\Extension\AbuseFilter\Tests\Integration\ProtectedVarsTestTrait;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Tests\Specials\SpecialPageTestBase;

/**
 * @group Database
 * @covers \MediaWiki\Extension\AbuseFilter\View\AbuseFilterViewDiff
 *
 * Indirectly covers:
 * @covers \MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionManager
 * @covers \MediaWiki\Extension\AbuseFilter\View\AbuseFilterView
 */
class AbuseFilterViewDiffTest extends SpecialPageTestBase {
	use AbuseFilterAuthorityTrait;
	use ProtectedVarsTestTrait;

	private Filter $currentRev;

	/**
	 * @inheritDoc
	 */
	protected function newSpecialPage(): SpecialAbuseFilter {
		$services = $this->getServiceContainer();
		$sp = new SpecialAbuseFilter(
			$services->getService( ServiceNames::PermManager ),
			$services->getObjectFactory()
		);
		$sp->setLinkRenderer(
			$services->getLinkRendererFactory()->create()
		);
		return $sp;
	}

	/**
	 * @inheritDoc
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->clearProtectedVarRelatedHooks();
	}

	/**
	 * @inheritDoc
	 */
	public function addDBDataOnce(): void {
		self::initializeAbuseFilterAuthorities();

		// Create revisions #1 and #2 which are public
		$this->createRevision( Flags::FILTER_PUBLIC );
		$this->createRevision( Flags::FILTER_PUBLIC );

		// Create revisions #3 and #4 which are private
		$this->createRevision( Flags::FILTER_HIDDEN );
		$this->createRevision( Flags::FILTER_HIDDEN );

		// Create revisions #5 and #6 which are suppressed
		$this->createRevision( Flags::FILTER_SUPPRESSED );
		$this->createRevision( Flags::FILTER_SUPPRESSED );

		// Create revisions #7 and #8 which are protected
		$this->createRevision( Flags::FILTER_USES_PROTECTED_VARS );
		$this->createRevision( Flags::FILTER_USES_PROTECTED_VARS );

		// Create revision #9 with all privacy restrictions
		$this->createRevision( null );

		$this->newSelectQueryBuilder()
			->field( 'COUNT(af_id)' )
			->table( 'abuse_filter' )
			->caller( __METHOD__ )
			->assertFieldValue( 1 );
		$this->newSelectQueryBuilder()
			->field( 'COUNT(afh_id)' )
			->table( 'abuse_filter_history' )
			->where( [ 'afh_filter' => 1 ] )
			->caller( __METHOD__ )
			->assertFieldValue( 9 );
	}

	private function createRevision( ?int $privacyLevel ): void {
		$specs = match ( $privacyLevel ) {
			Flags::FILTER_PUBLIC => [
				'name' => 'Public filter',
				'rules' => '1 = 0',
				'privacy' => $privacyLevel,
			],
			Flags::FILTER_HIDDEN => [
				'name' => 'Private filter',
				'rules' => '1 = 0',
				'privacy' => $privacyLevel,
			],
			Flags::FILTER_SUPPRESSED => [
				'name' => 'Suppressed filter',
				'rules' => '1 = 0',
				'privacy' => $privacyLevel,
			],
			Flags::FILTER_USES_PROTECTED_VARS => [
				'name' => 'Protected filter',
				'rules' => '1 = 0 & user_unnamed_ip = "1.2.3.4"',
				'privacy' => $privacyLevel,
			],
			default => [
				'name' => 'Filter with all privacy restrictions',
				'rules' => '1 = 0 & user_unnamed_ip = "1.2.3.4"',
				'privacy' =>
					Flags::FILTER_HIDDEN |
					Flags::FILTER_SUPPRESSED |
					Flags::FILTER_USES_PROTECTED_VARS,
			],
		};
		if ( isset( $this->currentRev ) ) {
			$filterId = 1;
		} else {
			$this->currentRev = MutableFilter::newDefault();
			$filterId = null;
		}
		$newRev = $this->getFilterFromSpecs( $specs + [
			'id' => 1,
			// Ensure that a field is changed
			'comments' => $this->currentRev->getComments() . 'c',
		] );

		$this->assertStatusGood( AbuseFilterServices::getFilterStore()->saveFilter(
			new UltimateAuthority( $this->getTestSysop()->getUserIdentity() ),
			$filterId,
			$newRev,
			$this->currentRev
		) );

		$this->currentRev = $newRev;
	}

	/**
	 * @dataProvider provideLoadDataInvalidFilterID
	 */
	public function testLoadDataInvalidFilterID( string $filter ): void {
		[ $html ] = $this->executeSpecialPage( "history/$filter/diff/prev/1", performer: self::$authorityCanViewAll );

		$this->assertStringContainsString( '(abusefilter-error-invalid-filter:', $html );
		$this->assertStringContainsString( '(abusefilter-return)', $html );
		$this->assertStringNotContainsString( '(abusefilter-history-backedit', $html );
		$this->assertStringNotContainsString( '(abusefilter-diff-backhistory', $html );
	}

	public static function provideLoadDataInvalidFilterID(): array {
		return [
			'non-numeric' => [ 'filter' => 'abc' ],
			'zero' => [ 'filter' => '0' ],
			'negative number' => [ 'filter' => '-1' ],
			'decimal' => [ 'filter' => '1.1' ],
		];
	}

	public function testLoadDataNonexistingFilterID(): void {
		[ $html ] = $this->executeSpecialPage( 'history/2/diff/prev/1', performer: self::$authorityCanViewAll );

		$this->assertStringContainsString( '(abusefilter-error-nonexisting-filter: 2)', $html );
		$this->assertStringContainsString( '(abusefilter-return)', $html );
		$this->assertStringNotContainsString( '(abusefilter-history-backedit', $html );
		$this->assertStringNotContainsString( '(abusefilter-diff-backhistory', $html );
	}

	/**
	 * @dataProvider provideLoadDataWhenDiffInvalid
	 */
	public function testLoadDataWhenDiffInvalid( string $subPage ): void {
		[ $html ] = $this->executeSpecialPage( $subPage, performer: self::$authorityCanViewAll );

		$this->assertStringContainsString( '(abusefilter-diff-invalid)', $html );
		$this->assertStringNotContainsString( '(abusefilter-return)', $html );
		$this->assertStringContainsString( '(abusefilter-history-backedit', $html );
		$this->assertStringContainsString( '(abusefilter-diff-backhistory', $html );

		$errorPos = strpos( $html, '(abusefilter-diff-invalid)' );
		$this->assertGreaterThan(
			$errorPos,
			strpos( $html, '(abusefilter-history-backedit' ),
			'The backedit button should appear below the diff-invalid error message'
		);
		$this->assertGreaterThan(
			$errorPos,
			strpos( $html, '(abusefilter-diff-backhistory' ),
			'The backhistory button should appear below the diff-invalid error message'
		);
	}

	public static function provideLoadDataWhenDiffInvalid(): array {
		return [
			'Old version ID is invalid' => [ 'subPage' => 'history/1/diff/abc/1' ],
			'New version ID is invalid' => [ 'subPage' => 'history/1/diff/1/abc' ],
			'Old version ID does not exist' => [ 'subPage' => 'history/1/diff/123456/next' ],
			'New version ID does not exist' => [ 'subPage' => 'history/1/diff/prev/123456' ],
			'Old version ID is zero' => [ 'subPage' => 'history/1/diff/0/next' ],
			'New version ID is zero' => [ 'subPage' => 'history/1/diff/prev/0' ],
			'Old version ID is a negative number' => [ 'subPage' => 'history/1/diff/-1/next' ],
			'New version ID is a negative number' => [ 'subPage' => 'history/1/diff/prev/-1' ],
			'Old version ID is a decimal number' => [ 'subPage' => 'history/1/diff/1.1/next' ],
			'New version ID is a decimal number' => [ 'subPage' => 'history/1/diff/prev/1.1' ],
		];
	}

	/**
	 * @dataProvider provideLoadDataPermissionCheck
	 */
	public function testLoadDataPermissionCheck(
		string $subPage,
		callable $getAuthority,
		?string $expectedReason,
		bool $hookDenies = false
	): void {
		if ( $hookDenies ) {
			$this->setTemporaryHook(
				'AbuseFilterCanViewProtectedVariables',
				static function ( Authority $performer, array $variables, AFPermissionStatus $status ): void {
					$status->fatal( 'denied-by-hook' );
				}
			);
		}

		[ $html ] = $this->executeSpecialPage( $subPage, performer: $getAuthority() );

		if ( $expectedReason === null ) {
			$this->assertStringContainsString( '(abusefilter-diff-item)', $html );
			$this->assertStringNotContainsString( '(abusefilter-diff-error-cannot-view:', $html );
		} else {
			$this->assertStringNotContainsString( '(abusefilter-diff-item)', $html );
			$this->assertStringContainsString( '(abusefilter-diff-error-cannot-view:', $html );
			$this->assertStringContainsString( $expectedReason, $html );
		}
	}

	public static function provideLoadDataPermissionCheck(): array {
		$private = '(action-abusefilter-view-private)';
		$suppressed = '(abusefilter-error-cannot-view-suppressed)';
		$protected = '(action-abusefilter-access-protected-vars)';

		// The current version (#9) has all privacy restrictions, so the allowed cases also
		// check that only the two compared versions are taken into account.
		return [
			'old version public, new version public, allowed' => [
				'subPage' => 'history/1/diff/1/2',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => null,
			],
			'old version private, new version private, allowed' => [
				'subPage' => 'history/1/diff/3/4',
				'getAuthority' => static fn () => self::$authorityCanViewPrivate,
				'expectedReason' => null,
			],
			'old version suppressed, new version suppressed, allowed' => [
				'subPage' => 'history/1/diff/5/6',
				'getAuthority' => static fn () => self::$authorityCanViewSuppressed,
				'expectedReason' => null,
			],
			'old version protected, new version protected, allowed' => [
				'subPage' => 'history/1/diff/7/8',
				'getAuthority' => static fn () => self::$authorityCanViewProtected,
				'expectedReason' => null,
			],
			'old version protected, new version restricted, allowed' => [
				'subPage' => 'history/1/diff/8/9',
				'getAuthority' => static fn () => self::$authorityCanViewAll,
				'expectedReason' => null,
			],

			'old version private, new version public' => [
				'subPage' => 'history/1/diff/3/2',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $private,
			],
			'old version public, new version private' => [
				'subPage' => 'history/1/diff/2/3',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $private,
			],
			'old version suppressed, new version public' => [
				'subPage' => 'history/1/diff/5/2',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $suppressed,
			],
			'old version public, new version suppressed' => [
				'subPage' => 'history/1/diff/2/5',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $suppressed,
			],
			'old version protected, new version public' => [
				'subPage' => 'history/1/diff/7/2',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $protected,
			],
			'old version public, new version protected' => [
				'subPage' => 'history/1/diff/2/7',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $protected,
			],
			'old version public, new version protected, denied by hook' => [
				'subPage' => 'history/1/diff/2/7',
				'getAuthority' => static fn () => self::$authorityCanViewProtected,
				'expectedReason' => '(denied-by-hook)',
				'hookDenies' => true,
			],

			'prev as old version, old version private, new version suppressed' => [
				'subPage' => 'history/1/diff/prev/5',
				'getAuthority' => static fn () => self::$authorityCanViewSuppressed,
				'expectedReason' => $private,
			],
			'prev as new version, old version protected, new version suppressed' => [
				'subPage' => 'history/1/diff/7/prev',
				'getAuthority' => static fn () => self::$authorityCanViewProtected,
				'expectedReason' => $suppressed,
			],
			'next as old version, old version private, new version public' => [
				'subPage' => 'history/1/diff/next/2',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $private,
			],
			'next as new version, old version suppressed, new version protected' => [
				'subPage' => 'history/1/diff/6/next',
				'getAuthority' => static fn () => self::$authorityCanViewSuppressed,
				'expectedReason' => $protected,
			],
			'cur as old version, old version restricted, new version public' => [
				'subPage' => 'history/1/diff/cur/2',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $private,
			],
			'cur as new version, old version public, new version restricted' => [
				'subPage' => 'history/1/diff/2/cur',
				'getAuthority' => static fn () => self::$authorityCanViewPublic,
				'expectedReason' => $private,
			],
		];
	}
}
