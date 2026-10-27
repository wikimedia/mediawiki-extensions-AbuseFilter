<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Unit\Consequences;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\AbuseFilter\ActionSpecifier;
use MediaWiki\Extension\AbuseFilter\Consequences\Consequence\Block;
use MediaWiki\Extension\AbuseFilter\Consequences\Consequence\Consequence;
use MediaWiki\Extension\AbuseFilter\Consequences\Consequence\Throttle;
use MediaWiki\Extension\AbuseFilter\Consequences\Consequence\Warn;
use MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesExecutor;
use MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesFactory;
use MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesLookup;
use MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesRegistry;
use MediaWiki\Extension\AbuseFilter\Consequences\Parameters;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityUtils;
use MediaWikiUnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Test
 * @group AbuseFilter
 * @covers \MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesExecutor
 */
class ConsequencesExecutorTest extends MediaWikiUnitTestCase {
	/** @var bool Autoblocking flag passed to the most recent newBlock() call. */
	private bool $lastBlockAutoblocking;

	/**
	 * Returns a ConsequencesFactory where:
	 *  - all the ConsequenceDisablerConsequence's created will disable other consequences.
	 *  - the block expiry is set as normal
	 * @return ConsequencesFactory|MockObject
	 */
	private function getConsequencesFactory() {
		$consFactory = $this->createMock( ConsequencesFactory::class );
		$warn = $this->createMock( Warn::class );
		$warn->method( 'shouldDisableOtherConsequences' )->willReturn( true );
		$consFactory->method( 'newWarn' )->willReturn( $warn );
		$throttle = $this->createMock( Throttle::class );
		$throttle->method( 'shouldDisableOtherConsequences' )->willReturn( true );
		$consFactory->method( 'newThrottle' )->willReturn( $throttle );
		$consFactory->method( 'newBlock' )->willReturnCallback(
			function (
				Parameters $params, string $expiry, bool $preventsTalk, bool $isAutoblocking
			): Block {
				$this->lastBlockAutoblocking = $isAutoblocking;
				$block = $this->createMock( Block::class );
				$block->method( 'getExpiry' )->willReturn( $expiry );
				$block->method( 'getParameters' )->willReturn( $params );
				$block->method( 'preventsTalkEdit' )->willReturn( $preventsTalk );
				$block->method( 'isAutoblocking' )->willReturn( $isAutoblocking );
				return $block;
			}
		);
		return $consFactory;
	}

	private function getConsExecutor(
		array $consequences,
		?ConsequencesFactory $consFactory = null,
		array $customActions = []
	): ConsequencesExecutor {
		$locallyDisabledActions = [
			'flag' => false,
			'throttle' => false,
			'warn' => false,
			'disallow' => false,
			'blockautopromote' => true,
			'block' => true,
			'rangeblock' => true,
			'degroup' => true,
			'tag' => false
		];
		$options = new ServiceOptions(
			ConsequencesExecutor::CONSTRUCTOR_OPTIONS,
			[
				'AbuseFilterLocallyDisabledGlobalActions' => $locallyDisabledActions,
				'AbuseFilterBlockDuration' => '24 hours',
				'AbuseFilterAnonBlockDuration' => '24 hours',
				'AbuseFilterBlockAutopromoteDuration' => '5 days',
			]
		);
		$consRegistry = $this->createMock( ConsequencesRegistry::class );
		$consRegistry->method( 'getCustomActions' )->willReturn( $customActions );
		$dangerousActions = TestingAccessWrapper::constant( ConsequencesRegistry::class, 'DANGEROUS_ACTIONS' );
		$consRegistry
			->method( 'filterDangerousActionNames' )
			->willReturnCallback(
				static fn ( array $actionNames ): array => array_intersect(
					$actionNames, $dangerousActions
				)
			);
		$consLookup = $this->createMock( ConsequencesLookup::class );
		$consLookup->expects( $this->atLeastOnce() )
			->method( 'getConsequencesForFilters' )
			->with( array_keys( $consequences ) )
			->willReturn( $consequences );

		return new ConsequencesExecutor(
			$consLookup,
			$consFactory ?? $this->getConsequencesFactory(),
			$consRegistry,
			$this->createMock( FilterLookup::class ),
			new NullLogger,
			$this->createMock( UserIdentityUtils::class ),
			$options,
			new ActionSpecifier(
				'edit',
				$this->createMock( LinkTarget::class ),
				$this->createMock( UserIdentity::class ),
				'1.2.3.4',
				null
			),
			new VariableHolder
		);
	}

	public function testBlockWithExtraParameterKeepsDurations(): void {
		// A parameter added later must not turn this into a legacy block with the default expiry
		$consequences = [ 1 => [ 'block' => [ 'blocktalk', '1 day', '1 week', 'autoblock' ] ] ];
		$executor = $this->getConsExecutor( $consequences );
		$actual = $executor->getActualConsequencesToExecute( array_keys( $consequences ) );

		$this->assertSame( '1 day', $actual[1]['block']->getExpiry() );
	}

	/** @dataProvider provideOtherFilterWarning */
	public function testExecuteFilterActionsDefersAcknowledgedWarningForCaptcha(
		?bool $otherFilterWarns,
		bool $captchaFilterFirst
	): void {
		$warning = $this->createMock( Warn::class );
		$warning->method( 'shouldDisableOtherConsequences' )->willReturn( false );
		$warning->expects( $this->never() )->method( 'execute' );
		$captcha = $this->createMock( Consequence::class );
		$captcha->expects( $this->once() )->method( 'execute' )->willReturn( true );

		$consFactory = $this->createMock( ConsequencesFactory::class );
		$otherWarning = $this->createMock( Warn::class );
		$otherWarning->method( 'shouldDisableOtherConsequences' )->willReturn( $otherFilterWarns ?? false );
		$otherWarning->expects( $otherFilterWarns ? $this->once() : $this->never() )
			->method( 'execute' )->willReturn( true );
		$otherWarning->method( 'getMessage' )->willReturn( [ 'abusefilter-warning', 'Other filter', 2 ] );
		$warnings = $captchaFilterFirst ? [ $warning, $otherWarning ] : [ $otherWarning, $warning ];
		$consFactory->method( 'newWarn' )->willReturnOnConsecutiveCalls( ...$warnings );
		$expectedDeferred = $otherFilterWarns === false ? $warnings : [ $warning ];
		$actualDeferred = [];
		$consFactory->expects( $this->exactly( count( $expectedDeferred ) ) )->method( 'deferWarningReset' )
			->willReturnCallback( static function ( Warn $warn ) use ( &$actualDeferred ): void {
				$actualDeferred[] = $warn;
			} );
		$consFactory->expects( $otherFilterWarns ? $this->once() : $this->never() )
			->method( 'takeDeferredWarningResets' )->willReturn( [ $warning ] );
		$consequences = [ 1 => [ 'warn' => [], 'showcaptcha' => [] ] ];
		$expectedActions = [ 1 => [ 'showcaptcha' ] ];
		if ( $otherFilterWarns !== null ) {
			$consequences[2] = [ 'warn' => [] ];
			$expectedActions[2] = $otherFilterWarns ? [ 'warn' ] : [];
		}
		if ( !$captchaFilterFirst ) {
			$consequences = array_reverse( $consequences, true );
			$expectedActions = array_reverse( $expectedActions, true );
		}
		$executor = $this->getConsExecutor(
			$consequences,
			$consFactory,
			[ 'showcaptcha' => static fn () => $captcha ]
		);

		$status = $executor->executeFilterActions( array_keys( $consequences ) );
		$this->assertSame( !$otherFilterWarns, $status->isGood() );
		$this->assertSame( $expectedActions, $status->getValue() );
		$this->assertSame( $expectedDeferred, $actualDeferred );
	}

	public static function provideOtherFilterWarning(): array {
		return [
			'Only the CAPTCHA filter matches' => [ null, true ],
			'Another matching filter warns' => [ true, true ],
			'Another matching filter was acknowledged' => [ false, true ],
			'Another filter warns before the CAPTCHA filter' => [ true, false ],
			'An acknowledged filter precedes the CAPTCHA filter' => [ false, false ],
		];
	}

	/**
	 * @param string[] $blockParameters Stored parameters for the block action
	 * @param bool $expected Whether autoblocking should be enabled
	 *
	 * @dataProvider provideBlockAutoblockParameters
	 */
	public function testBlockAutoblockParameter( array $blockParameters, bool $expected ): void {
		$consequences = [ 1 => [ 'block' => $blockParameters ] ];
		$executor = $this->getConsExecutor( $consequences );
		$executor->getActualConsequencesToExecute( array_keys( $consequences ) );

		$this->assertSame( $expected, $this->lastBlockAutoblocking );
	}

	public static function provideBlockAutoblockParameters(): iterable {
		// Filters saved before the option existed have no fourth element, and autoblocking
		// was unconditional then, so their behaviour must not change.
		yield 'no fourth element, autoblocking stays on' => [
			'blockParameters' => [ 'blocktalk', '1 day', '1 week' ],
			'expected' => true,
		];
		yield 'autoblock requested' => [
			'blockParameters' => [ 'blocktalk', '1 day', '1 week', 'autoblock' ],
			'expected' => true,
		];
		yield 'autoblock disabled' => [
			'blockParameters' => [ 'blocktalk', '1 day', '1 week', 'noAutoblock' ],
			'expected' => false,
		];
	}

	/**
	 * @dataProvider provideDeduplicatedBlockAutoblock
	 */
	public function testDeduplicatedBlockAutoblock(
		string $longerAutoblock,
		string $shorterAutoblock,
		bool $expected
	): void {
		$consequences = [
			1 => [ 'block' => [ 'blocktalk', '1 week', '1 week', $longerAutoblock ] ],
			2 => [ 'block' => [ 'blocktalk', '1 day', '1 day', $shorterAutoblock ] ],
		];
		$executor = $this->getConsExecutor( $consequences );
		$actual = $executor->getActualConsequencesToExecute( array_keys( $consequences ) );

		$this->assertArrayNotHasKey( 'block', $actual[2] );
		$this->assertSame( '1 week', $actual[1]['block']->getExpiry() );
		$this->assertSame( $expected, $actual[1]['block']->isAutoblocking() );
	}

	public static function provideDeduplicatedBlockAutoblock(): iterable {
		yield 'only the shorter block autoblocks' => [
			'longerAutoblock' => 'noAutoblock',
			'shorterAutoblock' => 'autoblock',
			'expected' => true,
		];
		yield 'only the longer block autoblocks' => [
			'longerAutoblock' => 'autoblock',
			'shorterAutoblock' => 'noAutoblock',
			'expected' => true,
		];
		yield 'neither block autoblocks' => [
			'longerAutoblock' => 'noAutoblock',
			'shorterAutoblock' => 'noAutoblock',
			'expected' => false,
		];
	}

	/**
	 * @param array $rawConsequences A raw, unfiltered list of consequences
	 * @param array $expectedKeys
	 *
	 * @dataProvider provideConsequences
	 */
	public function testGetActualConsequencesToExecute(
		array $rawConsequences,
		array $expectedKeys
	): void {
		$executor = $this->getConsExecutor( $rawConsequences );
		$actual = $executor->getActualConsequencesToExecute( array_keys( $rawConsequences ) );

		$actualKeys = [];
		foreach ( $actual as $filter => $actions ) {
			$actualKeys[$filter] = array_keys( $actions );
		}

		$this->assertEquals( $expectedKeys, $actualKeys );
	}

	public static function provideConsequences(): array {
		return [
			'warn and throttle exclude other actions' => [
				[
					2 => [
						'warn' => [
							'abusefilter-warning'
						],
						'tag' => [
							'some tag'
						]
					],
					13 => [
						'throttle' => [
							'13',
							'14,15',
							'user'
						],
						'disallow' => []
					],
					168 => [
						'degroup' => []
					]
				],
				[
					2 => [ 'warn' ],
					13 => [ 'throttle' ],
					168 => [ 'degroup' ]
				],
			],
			'warn excludes other actions, block excludes disallow' => [
				[
					3 => [
						'tag' => [
							'some tag'
						]
					],
					'global-2' => [
						'warn' => [
							'abusefilter-beautiful-warning'
						],
						'degroup' => []
					],
					4 => [
						'disallow' => [],
						'block' => [
							'blocktalk',
							'15 minutes',
							'indefinite'
						]
					]
				],
				[
					3 => [ 'tag' ],
					'global-2' => [ 'warn' ],
					4 => [ 'block' ]
				],
			],
			'some global actions are disabled locally, the longest block is chosen' => [
				[
					'global-1' => [
						'blockautopromote' => [],
						'block' => [
							'blocktalk',
							'indefinite',
							'indefinite'
						]
					],
					1 => [
						'block' => [
							'blocktalk',
							'4 hours',
							'4 hours'
						]
					],
					2 => [
						'degroup' => [],
						'block' => [
							'blocktalk',
							'infinity',
							'never'
						]
					]
				],
				[
					'global-1' => [],
					1 => [],
					2 => [ 'degroup', 'block' ]
				],
			],
			'do not use a block that will be skipped as the longer one' => [
				[
					1 => [
						'warn' => [
							'abusefilter-warning'
						],
						'block' => [
							'blocktalk',
							'4 hours',
							'4 hours'
						]
					],
					2 => [
						'block' => [
							'blocktalk',
							'2 hours',
							'2 hours'
						]
					]
				],
				[
					1 => [ 'warn' ],
					2 => [ 'block' ]
				],
			],
		];
	}
}
