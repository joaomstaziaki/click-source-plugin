<?php
/**
 * 1.19.2: singular CPT caps must not poison manage_woocommerce as a meta-cap.
 */
class Test_Click_Source_Cpt_Caps extends WP_UnitTestCase {
	public function test_manage_woocommerce_is_not_a_post_type_meta_cap() {
		global $post_type_meta_caps;
		$this->assertFalse( isset( $post_type_meta_caps['manage_woocommerce'] ) );
	}

	public function test_source_does_not_map_singular_meta_caps() {
		$src = file_get_contents( dirname( __DIR__, 2 ) . '/click-source.php' );
		$this->assertDoesNotMatchRegularExpression(
			"/'edit_post'\\s*=>\\s*'manage_woocommerce'/",
			$src
		);
		$this->assertDoesNotMatchRegularExpression(
			"/'read_post'\\s*=>\\s*'manage_woocommerce'/",
			$src
		);
		$this->assertDoesNotMatchRegularExpression(
			"/'delete_post'\\s*=>\\s*'manage_woocommerce'/",
			$src
		);
	}

	public function test_granted_manage_woocommerce_still_returns_true() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$user    = get_userdata( $user_id );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user_id );
		$this->assertTrue( current_user_can( 'manage_woocommerce' ) );
	}

	public function test_published_link_is_editable_with_manage_woocommerce() {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$user    = get_userdata( $user_id );
		$user->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $user_id );

		$id = self::factory()->post->create( [
			'post_type'   => 'click_source_link',
			'post_status' => 'publish',
			'post_name'   => 'cap-edit-published',
		] );
		$this->assertTrue( current_user_can( 'edit_post', $id ) );
		$this->assertTrue( current_user_can( 'delete_post', $id ) );
	}
}
