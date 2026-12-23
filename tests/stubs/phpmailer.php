<?php
/**
 * PHPMailer stand-in for unit tests. WordPress is not loaded.
 *
 * @package Motored\Core
 */

namespace PHPMailer\PHPMailer;

/**
 * Records the properties SmtpMailer writes on phpmailer_init.
 */
class PHPMailer {

	/** @var string */
	public $Mailer = 'mail';

	/** @var string */
	public $Host = 'localhost';

	/** @var int */
	public $Port = 25;

	/** @var string */
	public $SMTPSecure = '';

	/** @var bool */
	public $SMTPAuth = false;

	/** @var string */
	public $AuthType = '';

	/** @var string */
	public $Username = '';

	/** @var string */
	public $Password = '';

	/** @var string */
	public $From = '';

	/** @var string */
	public $FromName = '';

	/** @var string */
	public $Sender = '';

	/**
	 * Marks the mailer as SMTP.
	 */
	public function isSMTP(): void {
		$this->Mailer = 'smtp';
	}
}
