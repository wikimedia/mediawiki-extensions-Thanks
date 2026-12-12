<?php

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\Restriction\ActionRestriction;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Thanks\Api\ApiCoreThank;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\User\TempUser\TempUserDetailsLookup;
use MediaWiki\User\User;
use Wikimedia\TestingAccessWrapper;

/**
 * Unit tests for the Thanks API module
 *
 * @group Thanks
 * @group API
 * @group Database
 *
 * @author Addshore
 */
class ApiCoreThankUnitTest extends ApiTestCase {

	protected function getModule() {
		$services = $this->getServiceContainer();
		return new ApiCoreThank(
			new ApiMain(),
			'thank',
			$services->getPermissionManager(),
			$services->getService( 'ThanksLogStore' ),
			$services->getNotificationService(),
			$services->getRevisionStore(),
			$services->getUserFactory(),
			$services->getTempUserDetailsLookup(),
			$services->getBlockManager(),
			$services->getDeferredBlockMaterializer()
		);
	}

	/**
	 * @dataProvider provideDieOnBadUser
	 * @covers \MediaWiki\Extension\Thanks\Api\ApiThank::dieOnBadUser
	 */
	public function testDieOnBadUser(
		bool $mockIsNamed,
		?bool $mockPingLimited,
		string $expectedError
	) {
		$user = $this->createMock( User::class );
		$user->expects( $this->once() )
			->method( 'isNamed' )
			->willReturn( $mockIsNamed );
		if ( $mockPingLimited !== null ) {
			$user->expects( $this->once() )
				->method( 'pingLimiter' )
				->willReturn( $mockPingLimited );
		}

		$module = TestingAccessWrapper::newFromObject( $this->getModule() );

		$this->expectApiErrorCodeFromCallback( $expectedError,
			static function () use ( $module, $user ) {
				$module->dieOnBadUser( $user );
			} );
	}

	public static function provideDieOnBadUser() {
		return [
			'anon' => [
				false,
				null,
				'notloggedin',
			],
			'ping' => [
				true,
				true,
				'ratelimited',
			],
		];
	}

	/**
	 * @dataProvider provideDieOnUserBlockedFromThanks
	 * @covers \MediaWiki\Extension\Thanks\Api\ApiThank::dieOnUserBlockedFromThanks
	 */
	public function testDieOnUserBlockedFromThanks(
		bool $sitewide,
		string $restrictionType,
		bool $deferred,
		?string $expectedError
	) {
		$services = $this->getServiceContainer();
		$this->overrideConfigValue( MainConfigNames::EnableMultiBlocks, true );
		$this->setGroupPermissions( 'sysop', 'deferredblock', true );

		$user = $this->getMutableTestUser()->getUser();
		$sysop = $this->getTestSysop()->getUser();
		RequestContext::getMain()->setUser( $user );

		$restrictions = [];
		if ( $restrictionType === 'thanks' ) {
			$restrictions[] = new ActionRestriction(
				0,
				$services->getBlockActionInfo()->getIdFromAction( 'thanks' )
			);
		} elseif ( $restrictionType === 'page' ) {
			$restrictions[] = new PageRestriction( 0, $this->getExistingTestPage()->getId() );
		}

		$status = $services->getBlockUserFactory()->newBlockUser(
			$user,
			$sysop,
			'infinity',
			__METHOD__,
			[
				'isPartial' => !$sitewide,
				'isDeferred' => $deferred,
			],
			$restrictions
		)->placeBlock();
		$this->assertStatusGood( $status );
		/** @var DatabaseBlock $block */
		$block = $status->getValue();

		$module = TestingAccessWrapper::newFromObject( $this->getModule() );

		if ( $expectedError !== null ) {
			$this->expectApiErrorCodeFromCallback( $expectedError,
				static function () use ( $module ) {
					$module->dieOnUserBlockedFromThanks();
				} );
		} else {
			$module->dieOnUserBlockedFromThanks();
		}

		$reloaded = $services->getDatabaseBlockStore()
			->newFromID( $block->getId(), true, false, true );
		$this->assertSame( $deferred && $expectedError === null, $reloaded->isDeferred() );
	}

	public static function provideDieOnUserBlockedFromThanks() {
		return [
			'sitewide blocked' => [ true, 'none', false, 'blocked' ],
			'sitewide deferred blocked' => [ true, 'none', true, 'blocked' ],
			'partial thanks blocked' => [ false, 'thanks', false, 'blocked' ],
			'partial thanks deferred blocked' => [ false, 'thanks', true, 'blocked' ],
			'partial page blocked' => [ false, 'page', false, null ],
			'partial page deferred blocked' => [ false, 'page', true, null ],
		];
	}

	/**
	 * @covers \MediaWiki\Extension\Thanks\Api\ApiThank::dieOnBadRecipient
	 */
	public function testDieOnBadRecipientExpiredTempUser() {
		$tempUserDetailsLookup = $this->createMock( TempUserDetailsLookup::class );
		$tempUserDetailsLookup->method( 'isExpired' )
			->willReturn( true );

		$services = $this->getServiceContainer();
		$module = TestingAccessWrapper::newFromObject( new ApiCoreThank(
			new ApiMain(),
			'thank',
			$services->getPermissionManager(),
			$services->getService( 'ThanksLogStore' ),
			$services->getNotificationService(),
			$services->getRevisionStore(),
			$services->getUserFactory(),
			$tempUserDetailsLookup,
			$services->getBlockManager(),
			$services->getDeferredBlockMaterializer()
		) );

		$user = $this->createMock( User::class );
		$user->method( 'getId' )->willReturn( 1 );
		$recipient = $this->createMock( User::class );
		$recipient->method( 'getId' )->willReturn( 2 );

		try {
			$module->dieOnBadRecipient( $user, $recipient );
			$this->fail( 'Expected ApiUsageException for an expired temporary recipient' );
		} catch ( ApiUsageException $exception ) {
			$this->assertApiErrorCode( 'invalidrecipient', $exception );
			$this->assertStatusMessage(
				'thanks-error-invalidrecipient-expired',
				$exception->getStatusValue()
			);
		}
	}

	// @todo test userAlreadySentThanksForRevision
	// @todo test getRevisionFromParams
	// @todo test getTitleFromRevision
	// @todo test getSourceFromParams
	// @todo test getUserIdFromRevision
	// @todo test markResultSuccess
	// @todo test sendThanks

}
