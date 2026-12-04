<?php
/**
 * Backup destination contract.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Where finished archives live. Today only LocalDestination (protected folder on this server). A remote one
 * (e.g. Google Drive) implements the same contract; its store() must run in its own Action Scheduler action
 * (chunked, resumable upload), never in a customer request.
 */
interface Destination {

	/**
	 * Lowercase id (a-z, 0-9, underscore).
	 */
	public function id(): string;

	/**
	 * Stores a finished archive under the given name.
	 *
	 * @param string $path Local path of the finished archive.
	 * @param string $name Archive file name (BackupNames::valid()).
	 * @return bool True when stored.
	 */
	public function store( string $path, string $name ): bool;

	/**
	 * Stored archives, newest first.
	 *
	 * @return list<array{name:string,type:string,size:int,time:int}>
	 */
	public function all(): array;

	/**
	 * Deletes one stored archive.
	 *
	 * @param string $name Archive file name.
	 */
	public function delete( string $name ): bool;
}
