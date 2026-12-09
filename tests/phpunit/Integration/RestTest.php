<?php
/**
 * REST routes: permissions and the main actions (§11).
 *
 * @package MT8\Sekisho
 */

namespace MT8\Sekisho\Tests\Integration;

use MT8\Sekisho\Workflow;

class RestTest extends TestCase {

	private function request( $method, $route, array $params = array() ) {
		$request = new \WP_REST_Request( $method, '/sekisho/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_routes_need_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( '/status', '/sources', '/decisions', '/policy', '/revisions', '/export', '/check' ) as $route ) {
			$this->assertSame( 403, $this->request( 'GET', $route )->get_status(), $route );
		}
		$this->assertSame( 403, $this->request( 'POST', '/slots', array( 'action' => 'observe' ) )->get_status() );
	}

	public function test_admin_workflow_over_rest() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $this->request( 'POST', '/slots', array( 'action' => 'observe' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'observe', $response->get_data()['stage'] );

		$response = $this->request( 'POST', '/policy', array( 'raw' => "default-src 'self'\nimg-src 'self' https://cdn.example.com", 'note' => 'Simpler' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'candidate', $response->get_data()['slot'] );

		$response = $this->request( 'POST', '/policy', array( 'raw' => "default-src 'self'; script-src 'nonce-abc'" ) );
		$this->assertSame( 400, $response->get_status() );

		$response = $this->request( 'GET', '/revisions', array( 'from' => 1, 'to' => 2 ) );
		$this->assertSame( 'tighten', $response->get_data()['change'] );

		$this->assertSame( 200, $this->request( 'POST', '/slots', array( 'action' => 'enforce' ) )->get_status() );
		$response = $this->request( 'GET', '/export', array( 'format' => 'nginx', 'slot' => 'enforced', 'reporting' => false ) );
		$this->assertStringContainsString( 'add_header Content-Security-Policy "default-src \'self\'; img-src \'self\' https://cdn.example.com" always;', $response->get_data()['text'] );

		$this->assertSame( 'enforce', Workflow::stage() );
		$this->assertSame( 200, $this->request( 'POST', '/slots', array( 'action' => 'off' ) )->get_status() );
		$this->assertSame( 'off', Workflow::stage() );
	}
}
