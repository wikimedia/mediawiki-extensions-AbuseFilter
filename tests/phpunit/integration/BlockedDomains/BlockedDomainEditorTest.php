<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\BlockedDomains;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\AbuseFilter\BlockedDomains\BlockedDomainEditor;
use MediaWiki\Extension\AbuseFilter\BlockedDomains\BlockedDomainValidator;
use MediaWiki\Extension\AbuseFilter\BlockedDomains\IBlockedDomainStorage;
use MediaWiki\Tests\Unit\HtmlAssertionHelperTrait;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\BlockedDomains\BlockedDomainEditor
 */
class BlockedDomainEditorTest extends MediaWikiIntegrationTestCase {
	use HtmlAssertionHelperTrait;

	private function getEditor(): BlockedDomainEditor {
		$title = Title::makeTitle( NS_SPECIAL, 'BlockedExternalDomains' );
		$context = new RequestContext();
		$context->setTitle( $title );
		return new BlockedDomainEditor(
			$context,
			$title,
			WANObjectCache::newEmpty(),
			$this->getServiceContainer()->getLinkRenderer(),
			$this->createMock( IBlockedDomainStorage::class ),
			$this->createMock( BlockedDomainValidator::class )
		);
	}

	public static function provideDomainRowNotes(): array {
		return [
			'notes given' => [ [ 'domain' => 'example.com', 'notes' => 'Spam' ], 'Spam' ],
			'notes missing' => [ [ 'domain' => 'example.com' ], '' ],
			'notes null' => [ [ 'domain' => 'example.com', 'notes' => null ], '' ],
		];
	}

	/**
	 * @dataProvider provideDomainRowNotes
	 */
	public function testDoDomainRow( array $domain, string $expectedNotes ): void {
		$editor = TestingAccessWrapper::newFromObject( $this->getEditor() );
		$row = $editor->doDomainRow( $domain, false );

		$this->assertStringContainsString( '<code>example.com</code>', $row );
		$notesCell = $this->assertSelectorMatchesOneElement(
			"<table><tr>$row</tr></table>",
			'td.mw-abusefilter-blockeddomains-notes'
		);
		$this->assertSame(
			"<td class=\"mw-abusefilter-blockeddomains-notes\">$expectedNotes</td>",
			$notesCell
		);
	}
}
