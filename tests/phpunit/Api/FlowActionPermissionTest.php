<?php

namespace Flow\Tests\Api;

use Flow\Actions\FlowAction;
use Flow\Container;
use Flow\Hooks;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Page\Article;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\TestingAccessWrapper;

/**
 * A Flow view the user may not see (the history without flow-view-history)
 * is a permission error page answering 403, not an internal error (500).
 *
 * @covers \Flow\Actions\FlowAction
 * @group Database
 * @group Flow
 * @group medium
 */
class FlowActionPermissionTest extends ApiTestCase {

	private function show( Title $title, string $action, User $user ): RequestContext {
		Hooks::resetFlowExtension();
		Container::reset();
		$context = RequestContext::getMain();
		$context->setRequest( new FauxRequest( [ 'action' => $action ] ) );
		$context->setUser( $user );
		$context->setTitle( $title );
		$context->setOutput( new \MediaWiki\Output\OutputPage( $context ) );
		( new FlowAction( Article::newFromTitle( $title, $context ), $context, $action ) )->show();
		return $context;
	}

	private static function status( RequestContext $context ): ?int {
		return TestingAccessWrapper::newFromObject( $context->getOutput() )->mStatusCode;
	}

	public function testHistoryIsAPermissionErrorWithoutTheRight() {
		$this->setGroupPermissions( '*', 'flow-view-history', false );
		$this->setGroupPermissions( 'sysop', 'flow-view-history', true );
		$topic = $this->createTopic();
		$title = Title::makeTitle( NS_TOPIC, ucfirst( $topic['topic-id'] ) );

		$sysop = $this->getTestSysop()->getUser();
		$context = $this->show( $title, 'history', $sysop );
		$this->assertNull( self::status( $context ), 'allowed: the history is shown' );

		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous();
		try {
			$this->show( $title, 'history', $anon );
			$this->fail( 'the history must be refused' );
		} catch ( PermissionsError $e ) {
			$this->assertSame( 'flow-error-insufficient-permission', $e->getMessageObject()->getKey() );
			$this->assertSame( 403, self::status( RequestContext::getMain() ) );
		}

		// The topic itself stays readable.
		$context = $this->show( $title, 'view', $anon );
		$this->assertNull( self::status( $context ) );
	}
}
