<?php
// Run only via wp eval-file in a local sandbox. All send attempts are intercepted.
use Motored\Core\Modules\Newsletter\SubscriberRepository as Store;
use Motored\Core\Modules\Newsletter\Service;
use Motored\Core\Modules\Newsletter\Privacy;
use Motored\Core\Modules\Newsletter\NewsletterMigration;
if ( ! defined('WP_CLI') || 'local' !== wp_get_environment_type() ) {exit;}
function motored_newsletter_check($ok,$case){
	if ( ! $ok ) {throw new RuntimeException($case);}
	echo "OK $case\n";
}
global $wpdb;
$address = 'nl+'.wp_generate_password(10,false).'@example.invalid';
$address = strtolower($address);
$mail = array();
$success = true;
add_filter('pre_wp_mail',static function($previous,$args)use(&$mail,&$success){
	$mail[] = $args['message'];
	return $success;
},PHP_INT_MAX,2);
motored_newsletter_check(NewsletterMigration::up() && NewsletterMigration::up(),'migration twice');
motored_newsletter_check(Service::normalize(strtoupper($address)) === $address && ! Service::normalize('oops'),'email validation');
$bucket = 'local-test:'.$address;
motored_newsletter_check(Store::allow($bucket,2) && Store::allow($bucket,2) && ! Store::allow($bucket,2),'database rate limit');
[$id,$generation] = Store::reserve($address,'footer',0);
try {
	motored_newsletter_check(true === Store::reserve($address,'footer',0),'duplicate');
	Service::send($id,$generation);
	Service::send($id,$generation);
	motored_newsletter_check(count($mail) === 1 && str_contains($mail[0],'Confirmá') && preg_match('/#(confirm\.\d+\.[a-f0-9]{64})/',$mail[0],$match),'one translated email');
	$code = $match[1];
	motored_newsletter_check( ! Service::apply('invalid') && 'pending' === Store::find($id)['status'],'invalid');
	motored_newsletter_check(Service::apply($code) && ! Service::apply($code),'consume once');
	$cancel = explode('#',Service::unsubscribe_url($id,$generation))[1];
	motored_newsletter_check(Service::apply($cancel) && Service::apply($cancel),'idempotent cancellation');
	[$id,$generation] = Store::reserve($address,'shortcode',0);
	$success = false;
	Service::send($id,$generation);
	motored_newsletter_check( ! Service::apply($code) && ! Service::apply($cancel) && Store::find($id)['cancelled_at'] && Store::find($id)['status'] === 'pending','rejoin, failed delivery and stale links');
	$wpdb->update(Store::table(),array('attempted_at' => '2001-01-01 00:00:00'),array('id' => $id));
	[$id,$generation] = Store::reserve($address,'shortcode',$id);
	$success = true;
	Service::send($id,$generation);
	preg_match('/#(confirm\.\d+\.[a-f0-9]{64})/',$mail[2],$match);
	$wpdb->update(Store::table(),array('expires_at' => '2001-01-01 00:00:00'),array('id' => $id));
	motored_newsletter_check( ! Service::apply($match[1]),'resend and expiry');
	$export = Privacy::export($address);
	motored_newsletter_check(count($export['data']) === 1 && ! str_contains(serialize($export),'token_hash') && Privacy::erase($address)['items_removed'] && ! Store::find($id),'export and erasure');
}finally { Store::delete($id);}
