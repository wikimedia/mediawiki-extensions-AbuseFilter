<?php

namespace MediaWiki\Extension\AbuseFilter\Maintenance;

use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Maintenance\Maintenance;
use Wikimedia\Rdbms\IDBAccessObject;

// @codeCoverageIgnoreStart
$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";
// @codeCoverageIgnoreEnd

class RemoveAbuseFilterUserSysop extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Remove the sysop group from the existing AbuseFilter system account on this wiki.' );
		$this->requireExtension( 'Abuse Filter' );
	}

	/** @inheritDoc */
	public function execute() {
		$services = $this->getServiceContainer();
		$user = AbuseFilterServices::getFilterUser( $services )->getExistingUserIdentity();
		if ( $user === null ) {
			$this->output( "No existing AbuseFilter system account found on this wiki.\n" );
			return;
		}

		$name = $user->getName();
		$groupManager = $services->getUserGroupManager();
		if ( !in_array( 'sysop', $groupManager->getUserGroups( $user, IDBAccessObject::READ_LATEST ), true ) ) {
			$this->output( "$name is already outside the sysop group.\n" );
			return;
		}

		if ( !$groupManager->removeUserFromGroup( $user, 'sysop' ) ) {
			$this->fatalError( "Failed to remove $name from the sysop group." );
		}
		$this->output( "Removed $name from the sysop group.\n" );
	}
}

// @codeCoverageIgnoreStart
$maintClass = RemoveAbuseFilterUserSysop::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
