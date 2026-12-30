<?php include_once( dirname(__FILE__).'/../common_header.php' ); ?>

<style type="text/css">

	.postbox h3 {
	    cursor: default;
	}

</style>

<div class="wrap wplister-page">
	<div class="icon32" style="background: url(<?php echo $wpl_plugin_url; ?>img/hammer-32x32.png) no-repeat;" id="wpl-icon"><br /></div>
	<?php if ( $wpl_account->id ): ?>
	<h2><?php echo __( 'Edit Account', 'wp-lister-for-ebay' ) ?></h2>
	<?php else: ?>
	<h2><?php echo __( 'New Account', 'wp-lister-for-ebay' ) ?></h2>
	<?php endif; ?>
	
	<?php echo $wpl_message ?>

	<form method="post" action="<?php echo $wpl_form_action; ?>">

	<!--
	<div id="titlediv" style="margin-top:10px; margin-bottom:5px; width:60%">
		<div id="titlewrap">1
			<label class="hide-if-no-js" style="visibility: hidden; " id="title-prompt-text" for="title">Enter title here</label>
			<input type="text" name="wplister_title" size="30" tabindex="1" value="<?php echo wple_esc_data( $wpl_account->title ); ?>" id="title" autocomplete="off">
		</div>
	</div>
	-->

	<div id="poststuff">
		<div id="post-body" class="metabox-holder columns-2">

			<div id="postbox-container-1" class="postbox-container">
				<div id="side-sortables" class="meta-box">
					<?php include('account_edit_sidebar.php') ?>
				</div>
			</div> <!-- #postbox-container-1 -->


			<!-- #postbox-container-2 -->
			<div id="postbox-container-2" class="postbox-container">
				<div class="meta-box-sortables ui-sortable">
					

					<div class="postbox" id="GeneralSettingsBox">
						<h3 class="hndle"><span><?php echo __( 'Account settings', 'wp-lister-for-ebay' ); ?></span></h3>
						<div class="inside">

							<div id="titlediv" style="margin-bottom:5px;">
								<div id="titlewrap">
									<label for="title" class="text_label"><?php echo __( 'Account Title', 'wp-lister-for-ebay' ); ?></label>
									<input type="text" name="wplister_title" size="30" value="<?php echo wple_esc_data( $wpl_account->title ); ?>" id="title" autocomplete="off" style="width:65%;">
								</div>
							</div>

							<label for="wpl-site_id" class="text_label">
								<?php echo __( 'eBay Site', 'wp-lister-for-ebay' ); ?>
                                <?php wplister_tooltip(__('Select which eBay site you want to use this account with. To work with multiple sites you need to add one account for each site.', 'wp-lister-for-ebay')) ?>
							</label>
							<select id="wpl-site_id" name="wplister_site_id" class=" required-entry select">
								<option value="">-- <?php echo __( 'Please select', 'wp-lister-for-ebay' ); ?> --</option>
								<?php foreach ($wpl_ebay_sites as $site_id => $site_title) : ?>
									<option value="<?php echo wple_esc_data( $site_id ) ?>" 
										<?php if ( $wpl_account->site_id == $site_id ) : ?>
											selected="selected"
										<?php endif; ?>
										><?php echo wple_esc_data( $site_title ) ?></option>
								<?php endforeach; ?>
							</select>
	
							<label for="wpl-account_is_active" class="text_label">
								<?php echo __( 'Account Status', 'wp-lister-for-ebay' ); ?>
                                <?php wplister_tooltip(__('If you deactivate an account, WP-Lister will stop updating products and orders for this account.', 'wp-lister-for-ebay')) ?>
							</label>
							<select id="wpl-account_is_active" name="wplister_account_is_active" class=" required-entry select">
								<option value="1" <?php if ( $wpl_account->active == 1 ) echo 'selected' ?> ><?php echo __( 'Enabled', 'wp-lister-for-ebay' ); ?></option>
								<option value="0" <?php if ( $wpl_account->active == 0 ) echo 'selected' ?> ><?php echo __( 'Disabled', 'wp-lister-for-ebay' ); ?></option>
							</select>
	
							<label for="wpl-paypal_email" class="text_label">
								<?php echo __( 'PayPal Account', 'wp-lister-for-ebay' ); ?>
                                <?php wplister_tooltip(__('To use PayPal you need to enter your PayPal address.', 'wp-lister-for-ebay')) ?>
							</label>
							<input type="text" name="wplister_paypal_email" id="wpl-paypal_email" value="<?php echo wple_esc_data( $wpl_account->paypal_email ) ?>" class="text_input" />
	
			                <?php if ( WPL_Setup::isV2() ) : ?>
							<label for="wpl-oosc_mode" class="text_label">
								<?php echo __( 'Out Of Stock Control', 'wp-lister-for-ebay' ); ?>
                                <?php wplister_tooltip(__('This option has to be enabled in your eBay account preferences on eBay directly. Please refresh your account details in WP-Lister when you have changed the setting on eBay.', 'wp-lister-for-ebay')) ?>
							</label>
							<select id="wpl-oosc_mode" name="wplister_oosc_mode" class=" required-entry select" disabled >
								<option value="1" <?php if ( $wpl_account->oosc_mode == 1 ) echo 'selected' ?> ><?php echo __( 'Active', 'wp-lister-for-ebay' ); ?></option>
								<option value="0" <?php if ( $wpl_account->oosc_mode == 0 ) echo 'selected' ?> ><?php echo __( 'Inactive', 'wp-lister-for-ebay' ); ?></option>
							</select>
							<p class="desc" style="display: block;">
								<?php echo __( 'More information about this option at', 'wp-lister-for-ebay' ); ?>
								<a href="http://pages.ebay.com/help/sell/multiple.html#outofstock" target="_blank">http://pages.ebay.com/help/sell/multiple.html</a>
							</p>
							<?php endif; ?>

							<div class="dev_box" style="display:none">

								<label for="wpl-sandbox_mode" class="text_label">
									<?php echo __( 'Sandbox', 'wp-lister-for-ebay' ); ?>
	                                <?php // wplister_tooltip('') ?>
								</label>
								<select id="wpl-sandbox_mode" name="wplister_sandbox_mode" class=" required-entry select">
									<option value="0" <?php if ( $wpl_account->sandbox_mode == 0 ) echo 'selected' ?> ><?php echo __( 'Production', 'wp-lister-for-ebay' ); ?> (<?php _e('default', 'wp-lister-for-ebay' ); ?>)</option>
									<option value="1" <?php if ( $wpl_account->sandbox_mode == 1 ) echo 'selected' ?> ><?php echo __( 'Sandbox enabled', 'wp-lister-for-ebay' ); ?></option>
								</select>
								<br class="clear" />

								<label for="wpl-token" class="text_label">
									<?php echo __( 'eBay Token', 'wp-lister-for-ebay' ); ?>
	                                <?php // wplister_tooltip('') ?>
								</label>
								<?php // the saved token is never rendered into the page - only a fingerprint ?>
								<input type="text" name="wplister_token" id="wpl-token" value="" autocomplete="off" spellcheck="false" class="text_input"
									placeholder="<?php echo esc_attr( $wpl_account->token ? __( 'Saved — leave empty to keep', 'wp-lister-for-ebay' ) : __( 'Not set', 'wp-lister-for-ebay' ) ); ?>" />
								<p class="desc" style="display: block;">
									<?php if ( $wpl_account->token ) : ?>
										<?php echo esc_html( sprintf( __( 'Saved (%s).', 'wp-lister-for-ebay' ), WPLE_SecretFieldHelper::fingerprint( $wpl_account->token ) ) ); ?>
										<?php if ( ! empty( $wpl_account->valid_until ) ) echo esc_html( sprintf( __( 'Valid until %s.', 'wp-lister-for-ebay' ), $wpl_account->valid_until ) ); ?>
										<br>
										<label style="float:none;width:auto;display:inline;">
											<input type="checkbox" name="wplister_token_remove" value="1" id="wpl-token_remove" />
											<?php echo esc_html__( 'Remove saved token', 'wp-lister-for-ebay' ); ?>
										</label>
									<?php else : ?>
										<?php echo esc_html__( 'No legacy token saved.', 'wp-lister-for-ebay' ); ?>
									<?php endif; ?>
									<?php if ( ! empty( $wpl_account->oauth_token ) || ! empty( $wpl_account->refresh_token ) ) : ?>
										<br><?php echo esc_html( sprintf( __( 'OAuth: access token %1$s, refresh token %2$s.', 'wp-lister-for-ebay' ),
											$wpl_account->oauth_token ? WPLE_SecretFieldHelper::fingerprint( $wpl_account->oauth_token ) : '-',
											$wpl_account->refresh_token ? WPLE_SecretFieldHelper::fingerprint( $wpl_account->refresh_token ) : '-' ) ); ?>
									<?php endif; ?>
								</p>
								<br class="clear" />

							</div>
							
						</div>
					</div>


					<div class="postbox dev_box" id="DebugInfoBox" style="display:none">
						<h3 class="hndle"><span><?php echo __( 'Debug Information', 'wp-lister-for-ebay' ); ?></span></h3>
						<div class="inside">

							<?php
								echo "<pre>";echo wple_esc_data( $wpl_account->user_details );echo"</pre>";
							?>
	
						</div>
					</div>


						
				</div> <!-- .meta-box-sortables -->
			</div> <!-- #postbox-container-1 -->



		</div> <!-- #post-body -->
		<br class="clear">
	</div> <!-- #poststuff -->

	</form>


	<?php if ( get_option('wplister_log_level') > 6 ): ?>
	<!-- <pre><?php echo esc_html( str_replace( '--', '- -', print_r( WPLE_SecretFieldHelper::redact( $wpl_account, array( 'token', 'oauth_token', 'refresh_token' ) ), true ) ) ); ?></pre> -->
	<?php endif; ?>


	<script type="text/javascript">

		jQuery( document ).ready( function () {

		});	
	
	</script>

</div>



	
