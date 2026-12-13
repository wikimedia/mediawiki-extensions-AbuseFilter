<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Unit;

use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\FilterUtils;
use MediaWikiUnitTestCase;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\FilterUtils
 */
class FilterUtilsTest extends MediaWikiUnitTestCase {

	/**
	 * @dataProvider providePrivacyLevels
	 */
	public function testPrivacyLevelFlags(
		int $privacyLevel,
		bool $isHidden,
		bool $isProtected,
		bool $isSuppressed,
	): void {
		$this->assertSame( $isHidden, FilterUtils::isHidden( $privacyLevel ), 'isHidden' );
		$this->assertSame( $isProtected, FilterUtils::isProtected( $privacyLevel ), 'isProtected' );
		$this->assertSame( $isSuppressed, FilterUtils::isSuppressed( $privacyLevel ), 'isSuppressed' );
	}

	public static function providePrivacyLevels(): array {
		return [
			'public' => [
				'privacyLevel' => Flags::FILTER_PUBLIC,
				'isHidden' => false,
				'isProtected' => false,
				'isSuppressed' => false,
			],
			'hidden' => [
				'privacyLevel' => Flags::FILTER_HIDDEN,
				'isHidden' => true,
				'isProtected' => false,
				'isSuppressed' => false,
			],
			'protected' => [
				'privacyLevel' => Flags::FILTER_USES_PROTECTED_VARS,
				'isHidden' => false,
				'isProtected' => true,
				'isSuppressed' => false,
			],
			'suppressed' => [
				'privacyLevel' => Flags::FILTER_SUPPRESSED,
				'isHidden' => false,
				'isProtected' => false,
				'isSuppressed' => true,
			],
			'all flags' => [
				'privacyLevel' => Flags::FILTER_HIDDEN |
					Flags::FILTER_USES_PROTECTED_VARS |
					Flags::FILTER_SUPPRESSED,
				'isHidden' => true,
				'isProtected' => true,
				'isSuppressed' => true,
			],
		];
	}
}
