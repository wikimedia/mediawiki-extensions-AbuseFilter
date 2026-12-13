<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration;

use MediaWiki\Extension\AbuseFilter\FilterUtils;
use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\FilterUtils
 */
class FilterUtilsTest extends MediaWikiIntegrationTestCase {

	/**
	 * @dataProvider provideLinkText
	 */
	public function testGetLinkToLatestDiff( ?string $text, string $expectedText ): void {
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'en' );

		$html = FilterUtils::getLinkToLatestDiff(
			$this->getServiceContainer()->getLinkRenderer(),
			12,
			$text
		);

		$this->assertStringContainsString( 'AbuseFilter/history/12/diff/prev/cur', $html );
		$this->assertStringContainsString( ">$expectedText</a>", $html );
	}

	public static function provideLinkText(): array {
		return [
			'no text' => [ null, 'Special:AbuseFilter/history/12/diff/prev/cur' ],
			'custom text' => [ 'diff', 'diff' ],
		];
	}
}
