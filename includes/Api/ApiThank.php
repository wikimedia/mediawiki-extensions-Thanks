<?php

namespace MediaWiki\Extension\Thanks\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiMain;
use MediaWiki\Block\BlockManager;
use MediaWiki\Block\DeferredBlockMaterializer;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Thanks\Storage\LogStore;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\User\TempUser\TempUserDetailsLookup;
use MediaWiki\User\User;

/**
 * Base API module for Thanks
 *
 * @ingroup API
 * @ingroup Extensions
 */
abstract class ApiThank extends ApiBase {

	public function __construct(
		ApiMain $main,
		string $action,
		// Unused, kept for callers from extensions
		PermissionManager $permissionManager,
		protected readonly LogStore $storage,
		protected readonly TempUserDetailsLookup $tempUserDetailsLookup,
		private ?BlockManager $blockManager = null,
		private ?DeferredBlockMaterializer $deferredBlockMaterializer = null,
	) {
		parent::__construct( $main, $action );
		$services = MediaWikiServices::getInstance();
		$this->blockManager ??= $services->getService( 'BlockManager' );
		$this->deferredBlockMaterializer ??= $services->getService( 'DeferredBlockMaterializer' );
	}

	protected function dieOnBadUser( User $user ) {
		if ( !$user->isNamed() ) {
			$this->dieWithError( 'thanks-error-notloggedin', 'notloggedin' );
		} elseif ( $user->pingLimiter( 'thanks-notification' ) ) {
			$this->dieWithError( [ 'thanks-error-ratelimited', $user->getName() ], 'ratelimited' );
		}
	}

	/**
	 * Check whether the user is blocked from this title. (This is not the same
	 * as checking whether they are sitewide blocked, because a sitewide blocked
	 * user may still be allowed to thank on their own talk page.)
	 *
	 * This is separate from dieOnBadUser because we need to know the title.
	 *
	 * @param PageIdentity $page
	 */
	protected function dieOnUserBlockedFromPage( PageIdentity $page ) {
		$this->dieIfBlocked( 'edit', $page );
	}

	/**
	 * Check whether the user is sitewide blocked or blocked from thanking.
	 *
	 * This is separate from dieOnUserBlockedFromPage because we need to know if the thank
	 * is related to a revision. (If it is, then use dieOnUserBlockedFromPage instead.)
	 */
	protected function dieOnUserBlockedFromThanks() {
		$this->dieIfBlocked();

		$user = $this->getUser();
		$block = $user->getBlock();
		if ( $block && $block->appliesToRight( 'thanks' ) ) {
			$this->dieBlocked( $block );
		}

		$sessionUser = RequestContext::getMain()->getUser();
		$canMaterialize = $this->isWriteMode() &&
			$this->mustBePosted() &&
			$sessionUser->isSafeToLoad() &&
			$sessionUser->getName() === $user->getName() &&
			$user->isRegistered();

		$matchedBlock = null;
		$materialized = false;
		foreach ( $this->deferredBlockMaterializer->getDeferredBlocks( $user ) as $deferredBlock ) {
			if ( $deferredBlock->appliesToRight( 'thanks' ) ) {
				$matchedBlock ??= $deferredBlock;
				if ( $canMaterialize && $this->deferredBlockMaterializer->materialize( $deferredBlock ) ) {
					$materialized = true;
				}
			}
		}
		if ( $materialized ) {
			$this->blockManager->clearUserCache( $user );
		}
		if ( $matchedBlock ) {
			$this->dieBlocked( $matchedBlock );
		}
	}

	protected function dieOnBadRecipient( User $user, User $recipient ) {
		if ( $user->getId() === $recipient->getId() ) {
			$this->dieWithError( 'thanks-error-invalidrecipient-self', 'invalidrecipient' );
		} elseif ( $this->tempUserDetailsLookup->isExpired( $recipient ) ) {
			$this->dieWithError( 'thanks-error-invalidrecipient-expired', 'invalidrecipient' );
		} elseif ( !$this->getConfig()->get( 'ThanksSendToBots' ) && $recipient->isBot() ) {
			$this->dieWithError( 'thanks-error-invalidrecipient-bot', 'invalidrecipient' );
		}
	}

	protected function markResultSuccess( string $recipientName ) {
		$this->getResult()->addValue( null, 'result', [
			'success' => 1,
			'recipient' => $recipientName,
		] );
	}

	protected function haveAlreadyThanked( User $thanker, string $uniqueId ): bool {
		return $this->storage->haveThanked( $thanker, $uniqueId );
	}

	protected function logThanks( User $user, User $recipient, string $uniqueId ) {
		$this->storage->thank( $user, $recipient, $uniqueId );
	}

	/** @inheritDoc */
	public function needsToken() {
		return 'csrf';
	}

	/** @inheritDoc */
	public function isWriteMode() {
		// Writes to the Echo database and sometimes log tables.
		return true;
	}
}
