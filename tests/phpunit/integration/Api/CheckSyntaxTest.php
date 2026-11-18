<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\Api;

use MediaWiki\Extension\AbuseFilter\FilterValidator;
use MediaWiki\Extension\AbuseFilter\Parser\Exception\UserVisibleException;
use MediaWiki\Extension\AbuseFilter\Parser\Exception\UserVisibleWarning;
use MediaWiki\Extension\AbuseFilter\Parser\FilterEvaluator;
use MediaWiki\Extension\AbuseFilter\Parser\ParserStatus;
use MediaWiki\Extension\AbuseFilter\Parser\RuleCheckerFactory;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\Api\CheckSyntax
 * @group medium
 */
class CheckSyntaxTest extends ApiTestCase {
	use AbuseFilterApiTestTrait;
	use MockAuthorityTrait;

	public function testExecute_noPermissions() {
		$this->expectApiErrorCode( 'permissiondenied' );

		$this->setService( RuleCheckerFactory::SERVICE_NAME, $this->getRuleCheckerFactory() );

		$this->doApiRequest( [
			'action' => 'abusefilterchecksyntax',
			'filter' => 'sampleFilter',
		], null, null, $this->mockRegisteredNullAuthority() );
	}

	public function testExecute_Ok() {
		$input = 'sampleFilter';
		$status = new ParserStatus( null, [], 1 );
		$ruleChecker = $this->createMock( FilterEvaluator::class );
		$ruleChecker->method( 'checkSyntax' )->with( $input )
			->willReturn( $status );
		$this->setService( RuleCheckerFactory::SERVICE_NAME, $this->getRuleCheckerFactory( $ruleChecker ) );

		$result = $this->doApiRequest( [
			'action' => 'abusefilterchecksyntax',
			'filter' => $input,
		] );

		$this->assertArrayEquals(
			[ 'abusefilterchecksyntax' => [ 'status' => 'ok' ] ],
			$result[0],
			false,
			true
		);
	}

	public function testExecute_OkAndWarnings() {
		$input = 'sampleFilter';
		$warnings = [
			new UserVisibleWarning( 'exception-1', 3, [] ),
			new UserVisibleWarning( 'exception-2', 8, [ 'param' ] ),
		];
		$status = new ParserStatus( null, $warnings, 1 );
		$ruleChecker = $this->createMock( FilterEvaluator::class );
		$ruleChecker->method( 'checkSyntax' )->with( $input )
			->willReturn( $status );
		$this->setService( RuleCheckerFactory::SERVICE_NAME, $this->getRuleCheckerFactory( $ruleChecker ) );

		$result = $this->doApiRequest( [
			'action' => 'abusefilterchecksyntax',
			'filter' => $input,
		] );

		$this->assertArrayEquals(
			[
				'abusefilterchecksyntax' => [
					'status' => 'ok',
					'warnings' => [
						[
							'message' => '⧼abusefilter-parser-warning-exception-1⧽',
							'character' => 3,
						],
						[
							'message' => '⧼abusefilter-parser-warning-exception-2⧽',
							'character' => 8,
						],
					]
				]
			],
			$result[0],
			false,
			true
		);
	}

	public function testExecute_error() {
		$input = 'sampleFilter';
		$exception = new UserVisibleException( 'error-id', 4, [] );
		$status = new ParserStatus( $exception, [], 1 );
		$ruleChecker = $this->createMock( FilterEvaluator::class );
		$ruleChecker->method( 'checkSyntax' )->with( $input )
			->willReturn( $status );
		$this->setService( RuleCheckerFactory::SERVICE_NAME, $this->getRuleCheckerFactory( $ruleChecker ) );

		$result = $this->doApiRequest( [
			'action' => 'abusefilterchecksyntax',
			'filter' => $input,
		] );

		$this->assertArrayEquals(
			[
				'abusefilterchecksyntax' => [
					'status' => 'error',
					'message' => '⧼abusefilter-exception-error-id⧽',
					'character' => 4
				]
			],
			$result[0],
			false,
			true
		);
	}

	/**
	 * @dataProvider provideRuleLength
	 */
	public function testExecute_ruleLength( string $input, ?int $expectedCharacter ): void {
		$ruleChecker = $this->createMock( FilterEvaluator::class );
		$ruleChecker->method( 'checkSyntax' )->willReturn( new ParserStatus( null, [], 1 ) );
		$this->setService( RuleCheckerFactory::SERVICE_NAME, $this->getRuleCheckerFactory( $ruleChecker ) );

		$result = $this->doApiRequest( [
			'action' => 'abusefilterchecksyntax',
			'filter' => $input,
		] );

		if ( $expectedCharacter === null ) {
			$expected = [ 'status' => 'ok' ];
		} else {
			$expected = [
				'status' => 'error',
				'message' => wfMessage( 'abusefilter-edit-rule-length' )
					->numParams( strlen( $input ), FilterValidator::MAX_RULE_LENGTH )->text(),
				'character' => $expectedCharacter,
			];
		}
		$this->assertSame( $expected, $result[0]['abusefilterchecksyntax'] );
	}

	public static function provideRuleLength(): array {
		return [
			'exactly at the limit' => [ str_repeat( 'a', FilterValidator::MAX_RULE_LENGTH ), null ],
			'one byte over' => [
				str_repeat( 'a', FilterValidator::MAX_RULE_LENGTH + 1 ),
				FilterValidator::MAX_RULE_LENGTH,
			],
			// Byte offsets: two bytes each, so the limit falls between two characters
			'Cyrillic' => [ str_repeat( 'д', 40000 ), FilterValidator::MAX_RULE_LENGTH ],
			// Four bytes each, so the offset is rounded down to the last whole emoji
			'emoji' => [ str_repeat( '😀', 20000 ), 65528 ],
		];
	}

	public function testExecute_syntaxErrorBeforeRuleLength(): void {
		$exception = new UserVisibleException( 'error-id', 4, [] );
		$ruleChecker = $this->createMock( FilterEvaluator::class );
		$ruleChecker->method( 'checkSyntax' )->willReturn( new ParserStatus( $exception, [], 1 ) );
		$this->setService( RuleCheckerFactory::SERVICE_NAME, $this->getRuleCheckerFactory( $ruleChecker ) );

		$result = $this->doApiRequest( [
			'action' => 'abusefilterchecksyntax',
			'filter' => str_repeat( 'a', FilterValidator::MAX_RULE_LENGTH + 1 ),
		] );

		$this->assertSame( '⧼abusefilter-exception-error-id⧽', $result[0]['abusefilterchecksyntax']['message'] );
	}
}
