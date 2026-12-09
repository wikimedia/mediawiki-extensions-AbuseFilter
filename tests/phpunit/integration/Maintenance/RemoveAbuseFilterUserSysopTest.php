<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration;

use MediaWiki\Extension\AbuseFilter\Maintenance\RemoveAbuseFilterUserSysop;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\User\User;

/**
 * @group AbuseFilter
 * @group Database
 * @covers \MediaWiki\Extension\AbuseFilter\Maintenance\RemoveAbuseFilterUserSysop
 * @covers \MediaWiki\Extension\AbuseFilter\FilterUser::getExistingUserIdentity
 */
class RemoveAbuseFilterUserSysopTest extends MaintenanceBaseTestCase {
	protected function getMaintenanceClass(): string {
		return RemoveAbuseFilterUserSysop::class;
	}

	public function testRemovesOnlySysopFromTheSystemAccount(): void {
		$name = 'AbuseFilter test legacy system account';
		$this->setFilterUserName( $name );
		$user = User::newSystemUser( $name );
		$this->assertNotNull( $user );
		$unrelatedSysop = $this->getTestSysop()->getUser();
		$groups = $this->getServiceContainer()->getUserGroupManager();
		$groups->addUserToGroup( $user, 'sysop' );
		$groups->addUserToGroup( $user, 'bot' );

		$this->maintenance->execute();
		$this->assertSame( [ 'bot' ], $groups->getUserGroups( $user ) );
		$this->assertContains( 'sysop', $groups->getUserGroups( $unrelatedSysop ) );
		$this->maintenance->execute();
	}

	public function testSkipsARegularAccountWithTheFilterUserName(): void {
		$user = $this->getMutableTestUser( [ 'sysop' ] )->getUser();
		$this->setFilterUserName( $user->getName() );

		$this->maintenance->execute();
		$this->assertFalse( $user->isSystemUser() );
		$this->assertContains( 'sysop', $this->getServiceContainer()->getUserGroupManager()->getUserGroups( $user ) );
	}

	public function testDoesNotCreateTheSystemAccount(): void {
		$name = 'AbuseFilter test missing system account';
		$this->setFilterUserName( $name );

		$this->maintenance->execute();
		$this->newSelectQueryBuilder()
			->select( 'user_name' )
			->from( 'user' )
			->where( [ 'user_name' => $name ] )
			->assertEmptyResult();
	}

	public function testFailsWhenRemovingSysopIsRejected(): void {
		$name = 'AbuseFilter test system account with protected group';
		$this->setFilterUserName( $name );
		$user = User::newSystemUser( $name );
		$this->assertNotNull( $user );
		$this->getServiceContainer()->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
		$this->setTemporaryHook( 'UserRemoveGroup', static fn () => false );

		$this->expectCallToFatalError();
		$this->maintenance->execute();
	}

	private function setFilterUserName( string $name ): void {
		$this->overrideConfigValue( 'AbuseFilterUserName', $name );
		$this->overrideConfigValue( MainConfigNames::UseDatabaseMessages, true );
		$this->assertStatusGood( $this->editPage(
			'MediaWiki:Abusefilter-blocker',
			$name,
			performer: $this->getTestSysop()->getAuthority()
		) );
	}
}
