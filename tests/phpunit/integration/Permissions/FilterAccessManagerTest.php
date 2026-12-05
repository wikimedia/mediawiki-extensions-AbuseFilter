<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\Permissions;

use Generator;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionStatus as AFPermissionStatus;
use MediaWiki\Extension\AbuseFilter\Filter\ExistingFilter;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\HistoryFilter;
use MediaWiki\Extension\AbuseFilter\Filter\LastEditInfo;
use MediaWiki\Extension\AbuseFilter\Filter\Specs;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\Permissions\FilterAccessManager;
use MediaWiki\Extension\AbuseFilter\ServiceNames;
use MediaWiki\Extension\AbuseFilter\Tests\Integration\ProtectedVarsTestTrait;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\Permissions\FilterAccessManager
 */
class FilterAccessManagerTest extends MediaWikiIntegrationTestCase {
	use MockAuthorityTrait;
	use ProtectedVarsTestTrait;

	private const int FILTER_ID = 1;
	private const int HISTORY_ID = 1;

	protected function setUp(): void {
		parent::setUp();
		$this->clearProtectedVarRelatedHooks();
		$this->overrideConfigValues( [
			'AbuseFilterActionRestrictions' => [
				'throttle' => false,
				'warn' => false,
				'disallow' => false,
				'blockautopromote' => true,
				'block' => true,
				'rangeblock' => true,
				'degroup' => true,
				'tag' => false,
			],
		] );
	}

	private function getFilterAccessManager( ?ExistingFilter $lookupResponse = null ): FilterAccessManager {
		$filterLookup = null;
		if ( $lookupResponse !== null ) {
			$filterLookup = $this->createMock( FilterLookup::class );
			$filterLookup->method( 'getFilter' )->willReturn( $lookupResponse );
		}

		$services = $this->getServiceContainer();
		return new FilterAccessManager(
			$services->get( ServiceNames::ConsequencesRegistry ),
			$filterLookup ?? $services->get( ServiceNames::FilterLookup ),
			$services->get( ServiceNames::PermManager ),
		);
	}

	/**
	 * @param array{rules?:string,actions?:array,privacy?:int,global?:bool} $specs
	 */
	private function getExistingFilter( array $specs = [] ): ExistingFilter {
		$specs += [
			'rules' => '1 = 0',
			'actions' => [],
			'privacy' => Flags::FILTER_PUBLIC,
			'global' => false,
		];

		return new ExistingFilter(
			new Specs( $specs['rules'], '', 'Filter', array_keys( $specs['actions'] ), 'default' ),
			new Flags( true, false, $specs['privacy'], $specs['global'] ),
			$specs['actions'],
			$this->createMock( LastEditInfo::class ),
			self::FILTER_ID,
		);
	}

	/**
	 * @param array{rules?:string,actions?:array,privacy?:int,global?:bool} $specs
	 */
	private function getHistoryFilter( array $specs = [] ): HistoryFilter {
		$specs += [
			'rules' => '1 = 0',
			'actions' => [],
			'privacy' => Flags::FILTER_PUBLIC,
			'global' => false,
		];

		return new HistoryFilter(
			new Specs( $specs['rules'], '', 'Filter', array_keys( $specs['actions'] ), 'default' ),
			new Flags( true, false, $specs['privacy'], $specs['global'] ),
			$specs['actions'],
			$this->createMock( LastEditInfo::class ),
			self::FILTER_ID,
			self::HISTORY_ID,
		);
	}

	/**
	 * @param AFPermissionStatus $status
	 * @param 'permission'|'block'|'messages'|null $exclude
	 * @return string
	 */
	private static function getStatusErrorInfo( AFPermissionStatus $status, ?string $exclude = null ): string {
		// ::assertStatusGood used with AbuseFilterPermissionStatus would only report
		// "Status should be Good" without indicating which permission is missing or
		// which block affects the authority, since the status does not automatically
		// include error messages. Add this information manually to facilitate debugging.
		$info = [];

		if ( $exclude !== 'permission' ) {
			$info[] = 'permission: ' . ( $status->getPermission() ?? 'none' );
		}
		if ( $exclude !== 'block' ) {
			$info[] = 'block: ' . ( $status->getBlock() ? 'present' : 'none' );
		}
		if ( $exclude !== 'messages' ) {
			$keys = array_map( static fn ( $msg ) => $msg->getKey(), $status->getMessages() );
			$info[] = 'messages: ' . ( $keys !== [] ? implode( ', ', $keys ) : 'none' );
		}

		return ' (' . implode( '; ', $info ) . ')';
	}

	private function assertPermissionStatusGood( AFPermissionStatus $status ): void {
		$this->assertStatusGood( $status, 'Status should be Good' . self::getStatusErrorInfo( $status ) );
	}

	/**
	 * @param array{permission?:string,block?:bool,message?:string} $expected
	 * @param AFPermissionStatus $status
	 */
	private function assertPermissionStatusNotGood( array $expected, AFPermissionStatus $status ): void {
		$this->assertStatusNotGood( $status );

		if ( isset( $expected['permission'] ) ) {
			$exp = $expected['permission'];
			$act = $status->getPermission();
			$this->assertSame(
				$exp, $act,
				"Expected permission error for $exp, but got " . ( $act ?? 'none' )
				. self::getStatusErrorInfo( $status, 'permission' )
			);
		}
		if ( $expected['block'] ?? false ) {
			$this->assertNotNull(
				$status->getBlock(),
				'Status should have a block' . self::getStatusErrorInfo( $status, 'block' )
			);
		}
		if ( isset( $expected['message'] ) ) {
			$key = $expected['message'];
			$this->assertStatusMessage(
				$key, $status,
				// $exclude intentionally omitted
				"Status should have message $key" . self::getStatusErrorInfo( $status )
			);
		}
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
	 * @dataProvider provideCanView
	 */
	public function testCanViewStatus(
		?bool $blocked, array $rights,
		array $currentSpecs, ?array $historySpecs,
		array $expectedErrors, string $expectedCause,
	): void {
		$authority = $this->mockAuthorityWithOptionalBlockAndPermissions( $blocked, $rights );
		if ( $historySpecs !== null ) {
			$filter = $this->getHistoryFilter( $historySpecs );
			$lookupResponse = $this->getExistingFilter( $currentSpecs );
		} else {
			$filter = $this->getExistingFilter( $currentSpecs );
			$lookupResponse = null;
		}
		$status = $this->getFilterAccessManager( $lookupResponse )->canViewStatus( $authority, $filter );

		if ( $expectedErrors === [] ) {
			$this->assertPermissionStatusGood( $status );
		} else {
			$this->assertPermissionStatusNotGood( $expectedErrors, $status );
		}
		$this->assertSame( $expectedCause, $status->statusData['cause'] );
	}

	public function testCanViewStatusHookReturnsPartialBlockError(): void {
		$partialBlock = $this->createMock( DatabaseBlock::class );
		$partialBlock->method( 'isSitewide' )->willReturn( false );
		$this->setTemporaryHook(
			'AbuseFilterCanViewProtectedVariables',
			static function (
				Authority $performer, array $variables, AFPermissionStatus $status
			) use ( $partialBlock ): void {
				$status->setBlock( $partialBlock );
			}
		);

		$authority = $this->mockAuthorityWithOptionalBlockAndPermissions( false, [
			'abusefilter-view', 'abusefilter-access-protected-vars'
		] );
		$filter = $this->getExistingFilter( [
			'rules' => 'user_unnamed_ip = "1.2.3.4"',
			'privacy' => Flags::FILTER_USES_PROTECTED_VARS,
		] );
		$status = $this->getFilterAccessManager()->canViewStatus( $authority, $filter );

		$this->assertPermissionStatusNotGood( [ 'block' => true ], $status );
		$this->assertSame( $partialBlock, $status->getBlock() );
		$this->assertSame( 'view-blocked', $status->statusData['cause'] );
	}

	/**
	 * @dataProvider provideCanView
	 */
	public function testCanView(
		?bool $blocked, array $rights,
		array $currentSpecs, ?array $historySpecs,
		array $expectedErrors, string $expectedCause,
	): void {
		$authority = $this->mockAuthorityWithOptionalBlockAndPermissions( $blocked, $rights );
		if ( $historySpecs !== null ) {
			$filter = $this->getHistoryFilter( $historySpecs );
			$lookupResponse = $this->getExistingFilter( $currentSpecs );
		} else {
			$filter = $this->getExistingFilter( $currentSpecs );
			$lookupResponse = null;
		}

		$this->assertSame(
			$expectedErrors === [],
			$this->getFilterAccessManager( $lookupResponse )->canView( $authority, $filter )
		);
	}

	private static function provideBlockStates(): Generator {
		yield 'blocked sitewide' => true;
		yield 'partially blocked' => false;
		yield 'not blocked' => null;
	}

	public static function provideCanView(): Generator {
		$specs = [
			'public' => [ 'privacy' => Flags::FILTER_PUBLIC ],
			'private' => [ 'privacy' => Flags::FILTER_HIDDEN ],
			'suppressed' => [ 'privacy' => Flags::FILTER_SUPPRESSED ],
			'protected' => [
				'rules' => 'user_unnamed_ip = "1.2.3.4"',
				'privacy' => Flags::FILTER_USES_PROTECTED_VARS,
			],
		];
		$view = 'abusefilter-view';

		foreach ( self::provideBlockStates() as $blockState => $blocked ) {
			$blockedError = $blocked ? [ 'block' => true ] : null;

			// Lacks abusefilter-view
			foreach ( $specs as $privacy => $currentSpecs ) {
				$filter = "$privacy filter (current)";
				yield "$blockState, no rights, $filter" => [
					'blocked' => $blocked,
					'rights' => [],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => null,
					'expectedErrors' => [ 'permission' => $view ],
					'expectedCause' => 'view-view',
				];
			}

			foreach ( [ false, true ] as $historical ) {
				// Viewing a public filter's public revision, or
				// viewing a public filter's current revision
				if ( $historical ) {
					$filter = 'public filter (current), public filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['public'];
				} else {
					$filter = 'public filter (current)';
					$currentSpecs = $specs['public'];
					$historySpecs = null;
				}
				$right = $view;
				yield "$blockState, has $right, $filter" => [
					'blocked' => $blocked,
					'rights' => [ $view ],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => [],
					'expectedCause' => '',
				];

				// Viewing a private filter's public revision, or
				// viewing a private filter's current revision
				if ( $historical ) {
					$filter = 'public filter (current), private filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['private'];
				} else {
					$filter = 'private filter (current)';
					$currentSpecs = $specs['private'];
					$historySpecs = null;
				}
				$right = 'abusefilter-view-private';
				yield "$blockState, no extended rights, $filter" => [
					'blocked' => $blocked,
					'rights' => [ $view ],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => [ 'permission' => $right ],
					'expectedCause' => 'view-private',
				];
				foreach ( [ 'abusefilter-view-private', 'abusefilter-modify' ] as $right ) {
					yield "$blockState, has $right, $filter" => [
						'blocked' => $blocked,
						'rights' => [ $view, $right ],
						'currentSpecs' => $currentSpecs,
						'historySpecs' => $historySpecs,
						'expectedErrors' => $blockedError ?? [],
						'expectedCause' => $blocked ? 'view-blocked' : '',
					];
				}

				// Viewing a suppressed filter's public revision, or
				// viewing a suppressed filter's current revision
				if ( $historical ) {
					$filter = 'public filter (current), suppressed filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['suppressed'];
				} else {
					$filter = 'suppressed filter (current)';
					$currentSpecs = $specs['suppressed'];
					$historySpecs = null;
				}
				$right = 'viewsuppressed';
				yield "$blockState, no extended rights, $filter" => [
					'blocked' => $blocked,
					'rights' => [ $view ],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => [ 'message' => 'abusefilter-error-cannot-view-suppressed' ],
					'expectedCause' => 'view-suppressed',
				];
				yield "$blockState, has $right, $filter" => [
					'blocked' => $blocked,
					'rights' => [ $view, $right ],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => $blockedError ?? [],
					'expectedCause' => $blocked ? 'view-blocked' : '',
				];

				// Viewing a protected filter's public revision, or
				// viewing a protected filter's current revision
				if ( $historical ) {
					$filter = 'public filter (current), protected filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['protected'];
				} else {
					$filter = 'protected filter (current)';
					$currentSpecs = $specs['protected'];
					$historySpecs = null;
				}
				$right = 'abusefilter-access-protected-vars';
				yield "$blockState, no extended rights, $filter" => [
					'blocked' => $blocked,
					'rights' => [ $view ],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => [ 'permission' => $right ],
					'expectedCause' => 'view-protected',
				];
				yield "$blockState, has $right, $filter" => [
					'blocked' => $blocked,
					'rights' => [ $view, $right ],
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => $blockedError ?? [],
					'expectedCause' => $blocked ? 'view-blocked' : '',
				];
			}
		}

		// Viewing a private suppressed filter's current revision
		yield 'blocked sitewide, has viewsuppressed, private suppressed filter' => [
			'blocked' => true,
			'rights' => [ $view, 'viewsuppressed' ],
			'currentSpecs' => [
				'privacy' => Flags::FILTER_HIDDEN | Flags::FILTER_SUPPRESSED,
			],
			'historySpecs' => null,
			'expectedErrors' => [ 'permission' => 'abusefilter-view-private' ],
			'expectedCause' => 'view-private',
		];

		// Viewing a private protected filter's current revision
		yield 'blocked sitewide, has abusefilter-access-protected-vars, private protected filter' => [
			'blocked' => true,
			'rights' => [ $view, 'abusefilter-access-protected-vars' ],
			'currentSpecs' => [
				'rules' => 'user_unnamed_ip = "1.2.3.4"',
				'privacy' => Flags::FILTER_HIDDEN | Flags::FILTER_USES_PROTECTED_VARS,
			],
			'historySpecs' => null,
			'expectedErrors' => [ 'permission' => 'abusefilter-view-private' ],
			'expectedCause' => 'view-private',
		];

		// Viewing a suppressed filter's private revision
		yield 'blocked sitewide, has viewsuppressed but lacks abusefilter-view-private, '
			. 'suppressed filter (current), private filter (historical)' => [
			'blocked' => true,
			'rights' => [ $view, 'viewsuppressed' ],
			'currentSpecs' => $specs['private'],
			'historySpecs' => $specs['suppressed'],
			'expectedErrors' => [ 'permission' => 'abusefilter-view-private' ],
			'expectedCause' => 'view-private',
		];

		// Viewing a protected filter's private revision
		yield 'blocked sitewide, has abusefilter-access-protected-vars but lacks abusefilter-view-private, '
			. 'protected filter (current), private filter (historical)' => [
			'blocked' => true,
			'rights' => [ $view, 'abusefilter-access-protected-vars' ],
			'currentSpecs' => $specs['private'],
			'historySpecs' => $specs['protected'],
			'expectedErrors' => [ 'permission' => 'abusefilter-view-private' ],
			'expectedCause' => 'view-private',
		];
	}

	/**
	 * @dataProvider provideCanEdit
	 */
	public function testCanEditStatus(
		?bool $blocked, array $rights,
		array $currentSpecs, ?array $historySpecs,
		array $expectedErrors, string $expectedCause,
	): void {
		$authority = $this->mockAuthorityWithOptionalBlockAndPermissions( $blocked, $rights );
		if ( $historySpecs !== null ) {
			$filter = $this->getHistoryFilter( $historySpecs );
			$lookupResponse = $this->getExistingFilter( $currentSpecs );
		} else {
			$filter = $this->getExistingFilter( $currentSpecs );
			$lookupResponse = null;
		}
		$status = $this->getFilterAccessManager( $lookupResponse )->canEditStatus( $authority, $filter );

		if ( $expectedErrors === [] ) {
			$this->assertPermissionStatusGood( $status );
		} else {
			$this->assertPermissionStatusNotGood( $expectedErrors, $status );
		}
		$this->assertSame( $expectedCause, $status->statusData['cause'] );
	}

	/**
	 * @dataProvider provideCanEdit
	 */
	public function testCanEdit(
		?bool $blocked, array $rights,
		array $currentSpecs, ?array $historySpecs,
		array $expectedErrors, string $expectedCause,
	): void {
		$authority = $this->mockAuthorityWithOptionalBlockAndPermissions( $blocked, $rights );
		if ( $historySpecs !== null ) {
			$filter = $this->getHistoryFilter( $historySpecs );
			$lookupResponse = $this->getExistingFilter( $currentSpecs );
		} else {
			$filter = $this->getExistingFilter( $currentSpecs );
			$lookupResponse = null;
		}

		$this->assertSame(
			$expectedErrors === [],
			$this->getFilterAccessManager( $lookupResponse )->canEdit( $authority, $filter )
		);
	}

	public static function provideCanEdit(): Generator {
		$specs = [
			'public' => [ 'privacy' => Flags::FILTER_PUBLIC ],
			'global' => [ 'global' => true ],
			'restricted' => [ 'actions' => [ 'degroup' => [] ] ],
			'suppressed' => [ 'privacy' => Flags::FILTER_SUPPRESSED ],
		];

		$view = [ 'abusefilter-view' ];
		$edit = array_merge( $view, [ 'abusefilter-modify' ] );
		$editGlobal = array_merge( $edit, [ 'abusefilter-modify-global' ] );
		$editRestricted = array_merge( $edit, [ 'abusefilter-modify-restricted' ] );

		// To edit suppressed filters, the user first needs to be able to view them
		// by having the viewsuppressed permission
		$editCanViewSuppressed = array_merge( $edit, [ 'viewsuppressed' ] );
		$editSuppressed = array_merge( $editCanViewSuppressed, [ 'suppressrevision' ] );

		foreach ( self::provideBlockStates() as $blockState => $blocked ) {
			$blockedError = $blocked ? [ 'block' => true ] : null;

			$filter = 'public filter';
			$right = 'abusefilter-modify';
			yield "$blockState, does not have $right, $filter" => [
				'blocked' => $blocked,
				'rights' => $view,
				'currentSpecs' => $specs['public'],
				'historySpecs' => null,
				'expectedErrors' => [ 'permission' => $right ],
				'expectedCause' => 'edit-edit',
			];
			yield "$blockState, has $right, $filter" => [
				'blocked' => $blocked,
				'rights' => $edit,
				'currentSpecs' => $specs['public'],
				'historySpecs' => null,
				'expectedErrors' => $blockedError ?? [],
				'expectedCause' => $blocked ? 'edit-blocked' : '',
			];

			foreach ( [ false, true ] as $historical ) {
				// Editing a global filter's non-global revision, or
				// editing a global filter's current revision
				if ( $historical ) {
					$filter = 'non-global filter (current), global filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['global'];
				} else {
					$filter = 'global filter (current)';
					$currentSpecs = $specs['global'];
					$historySpecs = null;
				}
				$right = 'abusefilter-modify-global';
				yield "$blockState, does not have $right, $filter" => [
					'blocked' => $blocked,
					'rights' => $edit,
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => [ 'permission' => $right ],
					'expectedCause' => 'edit-global',
				];
				yield "$blockState, has $right, $filter" => [
					'blocked' => $blocked,
					'rights' => $editGlobal,
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => $blockedError ?? [],
					'expectedCause' => $blocked ? 'edit-blocked' : '',
				];

				// Editing a restricted filter's non-restricted revision, or
				// editing a restricted filter's current revision
				if ( $historical ) {
					$filter = 'non-restricted filter (current), restricted filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['restricted'];
				} else {
					$filter = 'restricted filter (current)';
					$currentSpecs = $specs['restricted'];
					$historySpecs = null;
				}
				$right = 'abusefilter-modify-restricted';
				yield "$blockState, does not have $right, $filter" => [
					'blocked' => $blocked,
					'rights' => $edit,
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => [ 'permission' => $right ],
					'expectedCause' => 'edit-restricted',
				];
				yield "$blockState, has $right, $filter" => [
					'blocked' => $blocked,
					'rights' => $editRestricted,
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => $blockedError ?? [],
					'expectedCause' => $blocked ? 'edit-blocked' : '',
				];

				// Editing a suppressed filter's non-suppressed revision, or
				// editing a suppressed filter's current revision
				if ( $historical ) {
					$filter = 'non-suppressed filter (current), suppressed filter (historical)';
					$currentSpecs = $specs['public'];
					$historySpecs = $specs['suppressed'];
				} else {
					$filter = 'suppressed filter (current)';
					$currentSpecs = $specs['suppressed'];
					$historySpecs = null;
				}
				$right = 'suppressrevision';
				yield "$blockState, does not have $right, $filter" => [
					'blocked' => $blocked,
					'rights' => $editCanViewSuppressed,
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					// Even though the authority has viewsuppressed, the block "revokes" this permission
					// in ::canViewStatus, so a sitewide-blocked performer cannot view the suppressed
					// filter in the first place
					'expectedErrors' => $blockedError ?? [ 'message' => 'abusefilter-error-cannot-edit-suppressed' ],
					'expectedCause' => $blocked ? 'view-blocked' : 'edit-suppressed',
				];
				yield "$blockState, has $right, $filter" => [
					'blocked' => $blocked,
					'rights' => $editSuppressed,
					'currentSpecs' => $currentSpecs,
					'historySpecs' => $historySpecs,
					'expectedErrors' => $blockedError ?? [],
					'expectedCause' => $blocked ? 'view-blocked' : '',
				];
			}
		}

		// Editing a global restricted filter's current revision
		yield 'blocked sitewide, has abusefilter-modify-restricted, global restricted filter' => [
			'blocked' => true,
			'rights' => $editRestricted,
			'currentSpecs' => [
				'global' => true,
				'actions' => [ 'degroup' => [] ],
			],
			'historySpecs' => null,
			'expectedErrors' => [ 'permission' => 'abusefilter-modify-global' ],
			'expectedCause' => 'edit-global',
		];

		// Editing a global suppressed filter's current revision
		yield 'not blocked, has suppressrevision, global suppressed filter' => [
			'blocked' => null,
			'rights' => $editSuppressed,
			'currentSpecs' => [
				'global' => true,
				'privacy' => Flags::FILTER_SUPPRESSED,
			],
			'historySpecs' => null,
			'expectedErrors' => [ 'permission' => 'abusefilter-modify-global' ],
			'expectedCause' => 'edit-global',
		];

		// Editing a restricted filter's global revision
		yield 'blocked sitewide, has abusefilter-modify-restricted but lacks abusefilter-modify-global, '
			. 'restricted filter (current), global filter (historical)' => [
			'blocked' => true,
			'rights' => $editRestricted,
			'currentSpecs' => $specs['restricted'],
			'historySpecs' => $specs['global'],
			'expectedErrors' => [ 'permission' => 'abusefilter-modify-global' ],
			'expectedCause' => 'edit-global',
		];

		// Editing a suppressed filter's global revision
		yield 'not blocked, has suppressrevision but lacks abusefilter-modify-global, '
			. 'suppressed filter (current), global filter (historical)' => [
			'blocked' => null,
			'rights' => $editSuppressed,
			'currentSpecs' => $specs['suppressed'],
			'historySpecs' => $specs['global'],
			'expectedErrors' => [ 'permission' => 'abusefilter-modify-global' ],
			'expectedCause' => 'edit-global',
		];
	}

	/**
	 * @dataProvider provideCanEditStatusCheckViewDisabled
	 */
	public function testCanEditStatusCheckViewDisabled(
		?bool $blocked, array $rights, array $currentSpecs, array $expectedErrors, string $expectedCause,
	): void {
		$status = $this->getFilterAccessManager()->canEditStatus(
			$this->mockAuthorityWithOptionalBlockAndPermissions( $blocked, $rights ),
			$this->getExistingFilter( $currentSpecs ),
			[ 'checkView' => false ],
		);

		if ( $expectedErrors === [] ) {
			$this->assertPermissionStatusGood( $status );
		} else {
			$this->assertPermissionStatusNotGood( $expectedErrors, $status );
		}
		$this->assertSame( $expectedCause, $status->statusData['cause'] );
	}

	public static function provideCanEditStatusCheckViewDisabled(): Generator {
		$viewEdit = [ 'abusefilter-view', 'abusefilter-modify' ];

		// Passing [ 'blocked' => true ] when a permission error is expected
		// since it should be prioritized over a block error
		yield 'does not have abusefilter-view' => [
			'blocked' => true,
			'rights' => [],
			'currentSpecs' => [],
			'expectedErrors' => [ 'permission' => 'abusefilter-view' ],
			'expectedCause' => 'view-view',
		];
		yield 'has abusefilter-modify but does not have abusefilter-view' => [
			'blocked' => true,
			'rights' => [ 'abusefilter-modify' ],
			'currentSpecs' => [],
			'expectedErrors' => [ 'permission' => 'abusefilter-view' ],
			'expectedCause' => 'view-view',
		];
		yield 'has abusefilter-view but does not have abusefilter-modify' => [
			'blocked' => true,
			'rights' => [ 'abusefilter-view' ],
			'currentSpecs' => [],
			'expectedErrors' => [ 'permission' => 'abusefilter-modify' ],
			'expectedCause' => 'edit-edit',
		];
		yield 'has both abusefilter-view and abusefilter-modify' => [
			'blocked' => null,
			'rights' => $viewEdit,
			'currentSpecs' => [],
			'expectedErrors' => [],
			'expectedCause' => '',
		];
		yield 'blocked sitewide, has both abusefilter-view and abusefilter-modify' => [
			// A sitewide block should still disable the edit rights
			'blocked' => true,
			'rights' => $viewEdit,
			'currentSpecs' => [],
			'expectedErrors' => [ 'block' => true ],
			'expectedCause' => 'edit-blocked',
		];

		$viewEditSuppress = array_merge( $viewEdit, [ 'viewsuppressed', 'suppressrevision' ] );

		yield 'has suppressrevision, suppressed filter' => [
			'blocked' => null,
			'rights' => $viewEditSuppress,
			'currentSpecs' => [ 'privacy' => Flags::FILTER_SUPPRESSED ],
			'expectedErrors' => [],
			'expectedCause' => '',
		];

		// Cases that would fail as a view-* error with [ 'checkView' => true ]
		yield 'has viewsuppressed but lacks suppressrevision, suppressed filter' => [
			'blocked' => null,
			'rights' => array_merge( $viewEdit, [ 'viewsuppressed' ] ),
			'currentSpecs' => [ 'privacy' => Flags::FILTER_SUPPRESSED ],
			'expectedErrors' => [ 'message' => 'abusefilter-error-cannot-edit-suppressed' ],
			'expectedCause' => 'edit-suppressed',
		];
		yield 'blocked sitewide, has suppressrevision, suppressed filter' => [
			'blocked' => true,
			'rights' => $viewEditSuppress,
			'currentSpecs' => [ 'privacy' => Flags::FILTER_SUPPRESSED ],
			'expectedErrors' => [ 'block' => true ],
			'expectedCause' => 'edit-blocked',
		];
	}
}
