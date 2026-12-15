<?php

namespace MediaWiki\Extension\AbuseFilter\View;

use MediaWiki\Content\TextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Diff\DifferenceEngine;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionManager;
use MediaWiki\Extension\AbuseFilter\Filter\ClosestFilterVersionNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\FilterNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\FilterVersionNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\HistoryFilter;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\Permissions\FilterAccessManager;
use MediaWiki\Extension\AbuseFilter\SpecsFormatter;
use MediaWiki\Extension\AbuseFilter\TableDiffFormatterFullContext;
use MediaWiki\Html\Html;
use MediaWiki\Linker\Linker;
use MediaWiki\Linker\LinkRenderer;
use OOUI;
use Wikimedia\Diff\Diff;

class AbuseFilterViewDiff extends AbuseFilterView {
	/**
	 * The old version of the filter
	 */
	private HistoryFilter $oldVersion;
	/**
	 * The new version of the filter
	 */
	private HistoryFilter $newVersion;
	/**
	 * The history ID of the next version, if any
	 */
	private ?int $nextHistoryId;
	/**
	 * @var (HistoryFilter|null)[] Versions loaded by ::loadSpec, keyed by spec
	 */
	private array $specCache = [];
	/**
	 * The ID of the filter
	 */
	private int $filter;

	public function __construct(
		AbuseFilterPermissionManager $afPermManager,
		private readonly SpecsFormatter $specsFormatter,
		private readonly FilterAccessManager $filterAccessManager,
		private readonly FilterLookup $filterLookup,
		IContextSource $context,
		LinkRenderer $linkRenderer,
		string $basePageName,
		array $params
	) {
		parent::__construct( $afPermManager, $context, $linkRenderer, $basePageName, $params );
		$this->specsFormatter->setMessageLocalizer( $this->getContext() );
	}

	/**
	 * Shows the page
	 */
	public function show(): void {
		if ( !$this->loadFilter() ) {
			return;
		}
		$showDiff = $this->loadData();

		$out = $this->getOutput();
		$out->enableOOUI();
		$out->addModuleStyles( [ 'oojs-ui.styles.icons-movement' ] );

		$links = [];
		foreach ( [
			'abusefilter-history-backedit' => $this->getTitle( $this->filter ),
			'abusefilter-diff-backhistory' => $this->getTitle( "history/$this->filter" ),
		] as $msg => $title ) {
			$links[] = new OOUI\ButtonWidget( [
				'label' => $this->msg( $msg )->text(),
				'href' => $title->getFullURL(),
			] );
		}

		$backlinks = (string)new OOUI\HorizontalLayout( [ 'items' => $links ] );
		$out->addHTML( $backlinks );

		if ( !$showDiff ) {
			return;
		}
		$out->addHTML( $this->formatDiff() );

		// Next and previous change links
		$buttons = [];
		$oldHistoryID = $this->oldVersion->getHistoryID();
		if ( $this->filterLookup->getFirstFilterVersionID( $this->filter ) !== $oldHistoryID ) {
			// Create a "previous change" link if this isn't the first change of the given filter
			$href = $this->getTitle( "history/$this->filter/diff/prev/$oldHistoryID" )->getFullURL();
			$buttons[] = new OOUI\ButtonWidget( [
				'label' => $this->msg( 'abusefilter-diff-prev' )->text(),
				'href' => $href,
				'icon' => 'previous'
			] );
		}

		if ( $this->nextHistoryId !== null ) {
			// Create a "next change" link if this isn't the last change of the given filter
			$href = $this->getTitle( "history/$this->filter/diff/prev/$this->nextHistoryId" )->getFullURL();
			$buttons[] = new OOUI\ButtonWidget( [
				'label' => $this->msg( 'abusefilter-diff-next' )->text(),
				'href' => $href,
				'icon' => 'next'
			] );
		}

		if ( count( $buttons ) > 0 ) {
			$buttons = new OOUI\HorizontalLayout( [
				'items' => $buttons,
				'classes' => [ 'mw-abusefilter-history-buttons' ]
			] );
			$out->addHTML( (string)$buttons );
		}
	}

	private function loadFilter(): bool {
		$filter = $this->mParams[1];
		if ( !ctype_digit( $filter ) || (int)$filter <= 0 ) {
			$this->showUnrecoverableError(
				$this->msg( 'abusefilter-error-invalid-filter' )->plaintextParams( $filter )
			);
			return false;
		}
		$this->filter = $filter = (int)$filter;

		try {
			$this->filterLookup->getFilter( $filter, false );
		} catch ( FilterNotFoundException ) {
			$this->showUnrecoverableError(
				$this->msg( 'abusefilter-error-nonexisting-filter' )->numParams( $filter )
			);
			return false;
		}
		return true;
	}

	private function loadData(): bool {
		$oldSpec = $this->mParams[3];
		$newSpec = $this->mParams[4];
		$oldVersion = $this->loadSpec( $oldSpec, $newSpec );
		$newVersion = $this->loadSpec( $newSpec, $oldSpec );

		if ( $oldVersion === null || $newVersion === null ) {
			$this->getOutput()->addWikiMsg( 'abusefilter-diff-invalid' );
			return false;
		}
		$this->oldVersion = $oldVersion;
		$this->newVersion = $newVersion;

		foreach ( [
			// XXX: Copy to MutableFilter so that ::canViewStatus doesn't also check the
			// current version of the filter. Only the two compared versions matter here.
			MutableFilter::newFromParentFilter( $this->oldVersion ),
			MutableFilter::newFromParentFilter( $this->newVersion ),
		] as $filterObj ) {
			$status = $this->filterAccessManager->canViewStatus( $this->getAuthority(), $filterObj );
			if ( !$status->isGood() ) {
				$this->getOutput()->addWikiMsg(
					$status->getErrorListMessage( 'abusefilter-diff-error-cannot-view', $this->getContext() )
				);
				return false;
			}
		}

		try {
			$this->nextHistoryId = $this->filterLookup->getClosestVersion(
				$this->newVersion->getHistoryID(),
				$this->filter,
				FilterLookup::DIR_NEXT
			)->getHistoryID();
		} catch ( ClosestFilterVersionNotFoundException ) {
			$this->nextHistoryId = null;
		}

		return true;
	}

	private function loadSpec( string $spec, string $otherSpec ): ?HistoryFilter {
		static $dependentSpecs = [ 'prev', 'next' ];

		if ( isset( $this->specCache[$spec] ) ) {
			return $this->specCache[$spec];
		}

		$filterObj = null;
		if ( ( $spec === 'prev' || $spec === 'next' ) && !in_array( $otherSpec, $dependentSpecs, true ) ) {
			$other = $this->loadSpec( $otherSpec, $spec );

			if ( !$other ) {
				return null;
			}

			$dir = $spec === 'prev' ? FilterLookup::DIR_PREV : FilterLookup::DIR_NEXT;
			try {
				$filterObj = $this->filterLookup->getClosestVersion( $other->getHistoryID(), $this->filter, $dir );
			} catch ( ClosestFilterVersionNotFoundException ) {
				$t = $this->getTitle( "history/$this->filter/item/" . $other->getHistoryID() );
				$this->getOutput()->redirect( $t->getFullURL() );
				return null;
			}
		}

		if ( $filterObj === null ) {
			try {
				if ( ctype_digit( $spec ) && (int)$spec > 0 ) {
					$filterObj = $this->filterLookup->getFilterVersion( (int)$spec, $this->filter );
				} elseif ( $spec === 'cur' ) {
					$filterObj = $this->filterLookup->getLastHistoryVersion( $this->filter );
				}
			} catch ( FilterNotFoundException | FilterVersionNotFoundException ) {
			}
		}

		$this->specCache[$spec] = $filterObj;
		return $filterObj;
	}

	/**
	 * @param HistoryFilter $filterVersion
	 * @return string raw html for the <th> element
	 */
	private function getVersionHeading( HistoryFilter $filterVersion ): string {
		$text = $this->getLanguage()->userTimeAndDate(
			$filterVersion->getTimestamp(),
			$this->getUser()
		);
		$history_id = $filterVersion->getHistoryID();
		$title = $this->getTitle( "history/$this->filter/item/$history_id" );

		$versionLink = $this->linkRenderer->makeLink( $title, $text );
		$userIdentity = $filterVersion->getUserIdentity();
		$userLink = Linker::userLink(
			$userIdentity->getId(),
			$userIdentity->getName()
		);
		return Html::rawElement(
			'th',
			[],
			$this->msg( 'abusefilter-diff-version' )
				->rawParams( $versionLink, $userLink )
				->params( $userIdentity->getName() )
				->parse()
		);
	}

	private function formatDiff(): string {
		$oldVersion = $this->oldVersion;
		$newVersion = $this->newVersion;

		// headings
		$headings = Html::rawElement(
			'th',
			[],
			$this->msg( 'abusefilter-diff-item' )->parse()
		);
		$headings .= $this->getVersionHeading( $oldVersion );
		$headings .= $this->getVersionHeading( $newVersion );
		$headings = Html::rawElement( 'tr', [], $headings );

		$body = '';
		// Basic info
		$info = $this->getDiffRow( 'abusefilter-edit-description', $oldVersion->getName(), $newVersion->getName() );
		$info .= $this->getDiffRow(
			'abusefilter-edit-group',
			$this->specsFormatter->nameGroup( $oldVersion->getGroup() ),
			$this->specsFormatter->nameGroup( $newVersion->getGroup() )
		);
		$info .= $this->getDiffRow(
			'abusefilter-edit-flags',
			$this->specsFormatter->formatFilterFlags( $oldVersion, $this->getLanguage() ),
			$this->specsFormatter->formatFilterFlags( $newVersion, $this->getLanguage() )
		);

		$info .= $this->getDiffRow( 'abusefilter-edit-notes', $oldVersion->getComments(), $newVersion->getComments() );
		if ( $info !== '' ) {
			$body .= $this->getHeaderRow( 'abusefilter-diff-info' ) . $info;
		}

		$pattern = $this->getDiffRow( 'abusefilter-edit-rules', $oldVersion->getRules(), $newVersion->getRules() );
		if ( $pattern !== '' ) {
			$body .= $this->getHeaderRow( 'abusefilter-diff-rules' ) . $pattern;
		}

		$actions = $this->getDiffRow(
			'abusefilter-edit-consequences',
			$this->stringifyActions( $oldVersion->getActions() ) ?: [ '' ],
			$this->stringifyActions( $newVersion->getActions() ) ?: [ '' ]
		);
		if ( $actions !== '' ) {
			$body .= $this->getHeaderRow( 'abusefilter-edit-consequences' ) . $actions;
		}

		$tableHead = Html::rawElement( 'thead', [], $headings );
		$tableBody = Html::rawElement( 'tbody', [], $body );
		$table = Html::rawElement(
			'table',
			[ 'class' => 'wikitable' ],
			$tableHead . $tableBody
		);

		return Html::rawElement( 'h2', [], $this->msg( 'abusefilter-diff-title' )->parse() ) .
			$table;
	}

	/**
	 * @param string[][] $actions
	 * @return string[]
	 */
	private function stringifyActions( array $actions ): array {
		$lines = [];

		ksort( $actions );
		$language = $this->getLanguage();
		foreach ( $actions as $action => $parameters ) {
			$lines[] = $this->specsFormatter->formatAction( $action, $parameters, $language );
		}

		return $lines;
	}

	private function getHeaderRow( string $key ): string {
		$msg = $this->msg( $key )->parse();
		return Html::rawElement(
			'tr',
			[ 'class' => 'mw-abusefilter-diff-header' ],
			Html::rawElement( 'th', [ 'colspan' => 3 ], $msg )
		);
	}

	/**
	 * @param string $key
	 * @param string|string[] $old
	 * @param string|string[] $new
	 * @return string
	 */
	private function getDiffRow( string $key, string|array $old, string|array $new ): string {
		if ( !is_array( $old ) ) {
			$old = explode( "\n", TextContent::normalizeLineEndings( $old ) );
		}
		if ( !is_array( $new ) ) {
			$new = explode( "\n", TextContent::normalizeLineEndings( $new ) );
		}

		if ( $old === $new ) {
			return '';
		}

		$diffEngine = new DifferenceEngine( $this->getContext() );

		$diffEngine->showDiffStyle();

		$diff = new Diff( $old, $new );
		$formatter = new TableDiffFormatterFullContext();
		$formattedDiff = $diffEngine->addHeader( $formatter->format( $diff ), '', '' );

		$heading = Html::rawElement( 'th', [], $this->msg( $key )->parse() );
		$bodyCell = Html::rawElement( 'td', [ 'colspan' => 2 ], $formattedDiff );
		return Html::rawElement(
			'tr',
			[],
			$heading . $bodyCell
		) . "\n";
	}
}
