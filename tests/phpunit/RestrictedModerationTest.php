<?php

namespace Flow\Tests;

use Flow\Container;
use Flow\Data\Listener\RecentChangesListener;
use Flow\Log\ModerationLogger;
use Flow\Model\AbstractRevision;
use Flow\Model\PostRevision;
use Flow\RevisionActionPermissions;
use MediaWiki\User\User;

/**
 * Wikimedica: restricted content may be deleted (or suppressed) but not
 * hidden, stays reserved to the flow-restrict right once deleted, leaves no
 * public trace (recent changes, logs), and comes back restricted when
 * restored; publishing it stays a separate restore.
 *
 * @covers \Flow\Model\AbstractRevision::isOrWasRestricted
 * @covers \Flow\Model\AbstractRevision::getRestoredModerationState
 * @covers \Flow\RevisionActionPermissions::isRevisionAllowed
 * @covers \Flow\Model\AbstractRevision::moderationNeedsReason
 *
 * @group Database
 * @group Flow
 */
class RestrictedModerationTest extends PostRevisionTestCase {

	protected function setUp(): void {
		parent::setUp();
		// Storage only: no notifications nor recent changes for generated revisions.
		$this->clearExtraLifecycleHandlers();
		// Sysops see restricted and deleted content; "deleters" see deleted
		// content without the flow-restrict right.
		$this->setGroupPermissions( [
			'sysop' => [ 'flow-restrict' => true, 'flow-delete' => true, 'flow-view-deleted' => true, 'flow-hide' => true ],
			'deleter' => [ 'flow-delete' => true, 'flow-view-deleted' => true, 'flow-hide' => true, 'edit' => true ],
		] );
	}

	private function allowed( User $user, AbstractRevision $revision, string $action ): bool {
		return ( new RevisionActionPermissions( Container::get( 'flow_actions' ), $user ) )->isAllowed( $revision, $action );
	}

	/** [ rc_insert, log_type ] of an action on a revision. */
	private function traces( AbstractRevision $revision, string $action ): array {
		$actions = Container::get( 'flow_actions' );
		$rc = $actions->getValue( $action, 'rc_insert' );
		$log = $actions->getValue( $action, 'log_type' );
		return [
			(bool)( is_callable( $rc ) ? $rc( $revision, $this->createMock( RecentChangesListener::class ) ) : $rc ),
			(string)( is_callable( $log ) ? $log( $revision, $this->createMock( ModerationLogger::class ) ) : $log ),
		];
	}

	private function storedReply( PostRevision $topic, bool $restricted ): PostRevision {
		$reply = $this->generateObject( [
			'tree_parent_id' => $topic->getPostId()->getBinary(),
			'rev_change_type' => 'reply',
			'rev_mod_state' => $restricted ? AbstractRevision::MODERATED_RESTRICTED : AbstractRevision::MODERATED_NONE,
		], [], 1 );
		$this->store( $reply );
		return $reply;
	}

	public function testARestrictedReplyIsDeletedNotHiddenAndStaysRestricted() {
		$sysop = $this->getTestSysop()->getUser();
		$deleter = $this->getMutableTestUser( [ 'deleter' ] )->getUser();
		$topic = $this->generateObject();
		$this->store( $topic );
		$reply = $this->storedReply( $topic, true );

		// Hiding shows the content (collapsed) to everyone: refused.
		$this->assertFalse( $this->allowed( $sysop, $reply, 'hide-post' ) );
		// Deleting needs seeing it.
		$this->assertTrue( $this->allowed( $sysop, $reply, 'delete-post' ) );
		$this->assertFalse( $this->allowed( $deleter, $reply, 'delete-post' ) );
		$this->assertTrue( $this->allowed( $sysop, $reply, 'suppress-post' ) === $this->getServiceContainer()
			->getPermissionManager()->userHasRight( $sysop, 'flow-suppress' ) );

		$deleted = $reply->moderate( $sysop, AbstractRevision::MODERATED_DELETED, 'delete-post', 'Motif confidentiel' );
		$this->store( $deleted );
		$this->assertTrue( $deleted->isOrWasRestricted() );
		// Seeing deleted content does not open restricted content.
		$this->assertTrue( $this->allowed( $sysop, $deleted, 'view' ) );
		$this->assertFalse( $this->allowed( $deleter, $deleted, 'view' ) );
		$this->assertFalse( $this->allowed( $deleter, $deleted, 'restore-post' ) );
		// No public trace.
		$this->assertSame( [ false, '' ], $this->traces( $deleted, 'delete-post' ) );

		// Restored: restricted again, not published.
		$this->assertSame( AbstractRevision::MODERATED_RESTRICTED, $deleted->getRestoredModerationState() );
		$restored = $deleted->moderate( $sysop, $deleted->getRestoredModerationState(), 'restore-post', 'Erreur' );
		$this->store( $restored );
		$this->assertTrue( $restored->isRestricted() );
		$this->assertFalse( $this->allowed( $deleter, $restored, 'view' ) );
		$this->assertSame( [ false, '' ], $this->traces( $restored, 'restore-post' ) );
		// Publishing stays a separate restore.
		$this->assertSame( AbstractRevision::MODERATED_NONE, $restored->getRestoredModerationState() );

		// Suppressed after the deletion: still restricted underneath.
		$suppressed = $deleted->moderate( $sysop, AbstractRevision::MODERATED_SUPPRESSED, 'suppress-post', 'x' );
		$this->assertTrue( $suppressed->isOrWasRestricted() );
	}

	public function testPublishingRestrictedContentNeedsNoReason() {
		$topic = $this->generateObject();
		$this->store( $topic );
		$restricted = $this->storedReply( $topic, true );
		$public = $this->storedReply( $topic, false );

		// Unrestrict: optional reason.
		$this->assertFalse( $restricted->moderationNeedsReason( AbstractRevision::MODERATED_NONE ) );
		// Any other moderation still needs one.
		$this->assertTrue( $restricted->moderationNeedsReason( AbstractRevision::MODERATED_DELETED ) );
		$this->assertTrue( $public->moderationNeedsReason( AbstractRevision::MODERATED_RESTRICTED ) );
		$this->assertTrue( $public->moderationNeedsReason( AbstractRevision::MODERATED_HIDDEN ) );
		$deleted = $public->moderate( $this->getTestSysop()->getUser(), AbstractRevision::MODERATED_DELETED, 'delete-post', 'Spam' );
		$this->assertTrue( $deleted->moderationNeedsReason( AbstractRevision::MODERATED_NONE ) );
	}

	public function testPublicContentIsModeratedAsBefore() {
		$sysop = $this->getTestSysop()->getUser();
		$deleter = $this->getMutableTestUser( [ 'deleter' ] )->getUser();
		$topic = $this->generateObject();
		$this->store( $topic );
		$reply = $this->storedReply( $topic, false );

		$this->assertTrue( $this->allowed( $deleter, $reply, 'hide-post' ) );
		$this->assertTrue( $this->allowed( $deleter, $reply, 'delete-post' ) );
		$deleted = $reply->moderate( $deleter, AbstractRevision::MODERATED_DELETED, 'delete-post', 'Spam' );
		$this->store( $deleted );
		$this->assertFalse( $deleted->isOrWasRestricted() );
		$this->assertTrue( $this->allowed( $deleter, $deleted, 'view' ) );
		$this->assertSame( [ true, 'delete' ], $this->traces( $deleted, 'delete-post' ) );
		$this->assertSame( AbstractRevision::MODERATED_NONE, $deleted->getRestoredModerationState() );
		$this->assertTrue( $this->allowed( $sysop, $deleted, 'restore-post' ) );
	}
}
