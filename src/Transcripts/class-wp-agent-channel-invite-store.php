<?php
/**
 * Per-site invites to a native channel and the agents named with it.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Agents API owns this table.

/**
 * Stores invites and hands each one to a single person.
 *
 * @phpstan-type Invite array{id:int,channel_id:int,agents:list<string>,role:string,email:string,invited_by:int,accepted_by:int,created_gmt:string,expires_gmt:string}
 */
final class WP_Agent_Channel_Invite_Store {
	public const TABLE_SUFFIX          = 'agents_api_channel_invites';
	public const SCHEMA_VERSION        = '1';
	public const SCHEMA_VERSION_OPTION = 'agents_api_channel_invites_schema_version';

	/**
	 * Database connection.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Use the site's database unless another is given.
	 *
	 * @param \wpdb|null $database Database connection.
	 */
	public function __construct( ?\wpdb $database = null ) {
		/**
		 * WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$this->db = $database ?? $wpdb;
	}

	/** Table name on this site. */
	public function table_name(): string {
		return $this->db->prefix . self::TABLE_SUFFIX;
	}

	/** Create the table once per schema version. */
	public function maybe_install_schema(): bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION ) || $this->install_schema();
	}

	/** Create or update the table. */
	public function install_schema(): bool {
		if ( ! function_exists( 'dbDelta' ) && is_file( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}

		$table   = $this->table_name();
		$collate = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 token_hash char(64) NOT NULL,
 channel_id bigint(20) unsigned NOT NULL,
 agents longtext NOT NULL,
 role varchar(191) NOT NULL DEFAULT '',
 email varchar(100) NOT NULL DEFAULT '',
 invited_by bigint(20) unsigned NOT NULL,
 accepted_by bigint(20) unsigned NOT NULL DEFAULT 0,
 created_gmt datetime NOT NULL,
 expires_gmt datetime NOT NULL,
 PRIMARY KEY  (id),
 UNIQUE KEY token_hash (token_hash),
 KEY channel_id (channel_id)
) {$collate};"
		);
		if ( $table !== $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) ) {
			return false;
		}
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		return true;
	}

	/**
	 * Store an invite and return it with its token. Only the token's hash is kept.
	 *
	 * @param int          $channel_id Native channel ID.
	 * @param string[]     $agents     Agent slugs the invite gives access to.
	 * @param string       $role       WordPress role for people new to the site, or ''.
	 * @param string       $email      Only this address may accept, or ''.
	 * @param int          $invited_by Inviting user ID.
	 * @param int          $lifetime   Seconds until the invite expires.
	 * @return array{invite:Invite,token:string}|null
	 */
	public function create( int $channel_id, array $agents, string $role, string $email, int $invited_by, int $lifetime ): ?array {
		$expired = $this->db->prepare( 'DELETE FROM %i WHERE expires_gmt <= %s', $this->table_name(), gmdate( 'Y-m-d H:i:s' ) );
		if ( null !== $expired ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			$this->db->query( $expired );
		}
		$token  = bin2hex( random_bytes( 32 ) );
		$saved  = $this->db->insert(
			$this->table_name(),
			array(
				'token_hash'  => hash( 'sha256', $token ),
				'channel_id'  => $channel_id,
				'agents'      => (string) wp_json_encode( $agents ),
				'role'        => $role,
				'email'       => $email,
				'invited_by'  => $invited_by,
				'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + $lifetime ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		$invite = false === $saved ? null : $this->find_by_token( $token );
		return null === $invite ? null : array(
			'invite' => $invite,
			'token'  => $token,
		);
	}

	/**
	 * Find an unexpired invite, accepted or not.
	 *
	 * @param string $token Invite token.
	 * @return Invite|null
	 */
	public function find_by_token( string $token ): ?array {
		return $this->rows( $this->db->prepare( 'SELECT * FROM %i WHERE token_hash = %s AND expires_gmt > %s', $this->table_name(), hash( 'sha256', $token ), gmdate( 'Y-m-d H:i:s' ) ) )[0] ?? null;
	}

	/**
	 * Get an invite by ID, in any state.
	 *
	 * @param int $id Invite ID.
	 * @return Invite|null
	 */
	public function get( int $id ): ?array {
		return $this->rows( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table_name(), $id ) )[0] ?? null;
	}

	/**
	 * List invites that can still be accepted, newest first.
	 *
	 * @param int $channel_id Native channel ID.
	 * @return list<Invite>
	 */
	public function pending( int $channel_id ): array {
		return $this->rows( $this->db->prepare( 'SELECT * FROM %i WHERE channel_id = %d AND accepted_by = 0 AND expires_gmt > %s ORDER BY id DESC', $this->table_name(), $channel_id, gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Delete an invite nobody has accepted.
	 *
	 * @param int $id Invite ID.
	 */
	public function cancel( int $id ): bool {
		return $this->changed_one( $this->db->prepare( 'DELETE FROM %i WHERE id = %d AND accepted_by = 0', $this->table_name(), $id ) );
	}

	/**
	 * Claim an invite for one person. Of several simultaneous calls, one succeeds.
	 *
	 * @param int $id      Invite ID.
	 * @param int $user_id Person accepting.
	 */
	public function claim( int $id, int $user_id ): bool {
		return $this->changed_one( $this->db->prepare( 'UPDATE %i SET accepted_by = %d WHERE id = %d AND accepted_by = 0 AND expires_gmt > %s', $this->table_name(), $user_id, $id, gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Return a claimed invite to pending when accepting it could not be completed.
	 *
	 * @param int $id      Invite ID.
	 * @param int $user_id Person who claimed it.
	 */
	public function release( int $id, int $user_id ): bool {
		return $this->changed_one( $this->db->prepare( 'UPDATE %i SET accepted_by = 0 WHERE id = %d AND accepted_by = %d', $this->table_name(), $id, $user_id ) );
	}

	/**
	 * Run a write and report whether it changed exactly one row.
	 *
	 * @param string|null $query Prepared query.
	 */
	private function changed_one( ?string $query ): bool {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare the query.
		return null !== $query && 1 === $this->db->query( $query );
	}

	/**
	 * Read invites.
	 *
	 * @param string|null $query Prepared query.
	 * @return list<Invite>
	 */
	private function rows( ?string $query ): array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare the query.
		$rows    = null === $query ? array() : $this->db->get_results( $query, ARRAY_A );
		$invites = array();
		foreach ( $rows ?? array() as $row ) {
			$agents    = json_decode( agents_conversation_sessions_string_value( $row['agents'] ?? '' ), true );
			$invites[] = array(
				'id'          => agents_conversation_sessions_int_value( $row['id'] ?? 0 ),
				'channel_id'  => agents_conversation_sessions_int_value( $row['channel_id'] ?? 0 ),
				'agents'      => array_values( array_filter( is_array( $agents ) ? $agents : array(), 'is_string' ) ),
				'role'        => agents_conversation_sessions_string_value( $row['role'] ?? '' ),
				'email'       => agents_conversation_sessions_string_value( $row['email'] ?? '' ),
				'invited_by'  => agents_conversation_sessions_int_value( $row['invited_by'] ?? 0 ),
				'accepted_by' => agents_conversation_sessions_int_value( $row['accepted_by'] ?? 0 ),
				'created_gmt' => agents_conversation_sessions_string_value( $row['created_gmt'] ?? '' ),
				'expires_gmt' => agents_conversation_sessions_string_value( $row['expires_gmt'] ?? '' ),
			);
		}
		return $invites;
	}
}
