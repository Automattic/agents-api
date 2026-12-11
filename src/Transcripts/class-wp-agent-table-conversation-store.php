<?php
/**
 * Opt-in table-backed conversation transcript store + lock primitive.
 *
 * A second WordPress-native default implementation of the conversation-session
 * contracts, backed by one per-site table (`{$wpdb->prefix}agents_api_sessions`)
 * instead of `wp_posts` + `wp_postmeta`. Behavior mirrors
 * `WP_Agent_Cpt_Conversation_Store`: same return shapes, owner handling,
 * pending-session and title semantics, and undecodable-transcript result.
 *
 * Dormant by default: it is only constructed (and its schema only installed)
 * when a consumer selects it with
 * `add_filter( 'agents_api_enable_default_conversation_store', fn() => 'table' )`.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Default table-backed conversation transcript store.
 *
 * Ownership is keyed by `(owner_type, owner_key)`; the int-user methods
 * delegate to the `_for_owner` variants. List and pending lookups filter on
 * `owner_scope`, a SHA-256 of the workspace + owner tuple, so the one index
 * those queries use stays short regardless of identifier lengths. The lock is
 * a single conditional UPDATE on the session row.
 */
final class WP_Agent_Table_Conversation_Store implements WP_Agent_Named_Conversation_Store, WP_Agent_Conversation_Lock {

	public const TABLE_SUFFIX = 'agents_api_sessions';

	public const SCHEMA_VERSION = '1';

	public const SCHEMA_VERSION_OPTION = 'agents_api_sessions_schema_version';

	/** Posts-to-table migration state: the last migrated post ID, or 'done'. */
	public const MIGRATION_OPTION = 'agents_api_sessions_migration';

	public const MIGRATION_BATCH_SIZE = 20;

	public const OWNER_TYPE_USER = 'user';

	/** @var array<string,true> Tables whose schema was verified during this request. */
	private static array $schema_checked = array();

	private ?\wpdb $database;

	/**
	 * @param \wpdb|null $database Database connection. Defaults to the global `$wpdb`.
	 */
	public function __construct( ?\wpdb $database = null ) {
		$this->database = $database;
	}

	/* ------------------------------- Schema -------------------------------- */

	/**
	 * Fully-qualified per-site table name.
	 */
	public function table_name(): string {
		return $this->db()->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * dbDelta-formatted CREATE TABLE statement.
	 *
	 * Kept free of engine and COMMENT clauses so the SQLite database
	 * integration can translate it.
	 */
	public function schema_sql(): string {
		$db      = $this->db();
		$table   = $this->table_name();
		$collate = $db->get_charset_collate();

		return "CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
session_id varchar(191) NOT NULL,
source_post_id bigint(20) unsigned DEFAULT NULL,
owner_scope char(64) NOT NULL,
workspace_type varchar(191) NOT NULL DEFAULT '',
workspace_id text NOT NULL,
owner_type varchar(191) NOT NULL DEFAULT 'user',
owner_key text NOT NULL,
agent_slug varchar(191) NOT NULL DEFAULT '',
context varchar(191) NOT NULL DEFAULT 'chat',
title text NOT NULL,
messages longtext NOT NULL,
metadata longtext NOT NULL,
provider varchar(191) NOT NULL DEFAULT '',
model varchar(191) NOT NULL DEFAULT '',
provider_response_id varchar(255) DEFAULT NULL,
token_id bigint(20) DEFAULT NULL,
lock_token varchar(64) NOT NULL DEFAULT '',
lock_expires_at bigint(20) NOT NULL DEFAULT 0,
last_read_at varchar(32) DEFAULT NULL,
expires_at varchar(32) DEFAULT NULL,
created_gmt datetime NOT NULL,
updated_gmt datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY session_id (session_id),
UNIQUE KEY source_post_id (source_post_id),
KEY owner_scope_created (owner_scope,created_gmt)
) {$collate};";
	}

	/**
	 * Install or upgrade the table when the stored schema version differs.
	 *
	 * Memoized per request, so callers can invoke it on every resolution.
	 */
	public function maybe_install_schema(): bool {
		$table = $this->table_name();
		if ( isset( self::$schema_checked[ $table ] ) ) {
			return true;
		}
		if ( function_exists( 'get_option' ) && self::SCHEMA_VERSION === get_option( self::SCHEMA_VERSION_OPTION ) ) {
			self::$schema_checked[ $table ] = true;
			return true;
		}

		return $this->install_schema();
	}

	/**
	 * Run dbDelta for the table and record the schema version.
	 */
	public function install_schema(): bool {
		if ( ! function_exists( 'dbDelta' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( ! function_exists( 'dbDelta' ) ) {
			return false;
		}

		dbDelta( $this->schema_sql() );

		if ( ! $this->table_exists() ) {
			return false;
		}

		if ( function_exists( 'update_option' ) ) {
			update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, true );
		}
		self::$schema_checked[ $this->table_name() ] = true;
		return true;
	}

	/**
	 * Whether the sessions table exists.
	 */
	public function table_exists(): bool {
		$db = $this->db();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->table_name() === $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $this->table_name() ) ) );
	}

	/**
	 * Canonical owner shape for a WordPress user ID.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{type:string,key:string}
	 */
	public static function user_owner( int $user_id ): array {
		return array(
			'type' => self::OWNER_TYPE_USER,
			'key'  => (string) $user_id,
		);
	}

	/* --------------------- Conversation store contract -------------------- */

	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat' ): string {
		return $this->create_session_for_owner( $workspace, self::user_owner( $user_id ), $agent_slug, $metadata, $context );
	}

	/** @return array<int,array<string,mixed>> */
	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		return $this->list_sessions_for_owner( $workspace, self::user_owner( $user_id ), $args );
	}

	/** @return array<string,mixed>|null */
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		return $this->get_recent_pending_session_for_owner( $workspace, self::user_owner( $user_id ), $seconds, $context, $token_id );
	}

	/**
	 * @phpstan-impure
	 * @return array<string,mixed>|null
	 */
	public function get_session( string $session_id ): ?array {
		$row = $this->find_row( $session_id );
		return null === $row ? null : $this->session_array( $row );
	}

	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		if ( null === $this->find_row( $session_id ) ) {
			return false;
		}
		$messages_json = wp_json_encode( array_values( $messages ) );
		$metadata_json = wp_json_encode( $metadata );
		if ( ! is_string( $messages_json ) || ! is_string( $metadata_json ) ) {
			return false;
		}

		$sql    = 'UPDATE %i SET messages = %s, metadata = %s, updated_gmt = %s';
		$values = array( $this->table_name(), $messages_json, $metadata_json, self::now() );
		if ( '' !== $provider ) {
			$sql     .= ', provider = %s';
			$values[] = $provider;
		}
		if ( '' !== $model ) {
			$sql     .= ', model = %s';
			$values[] = $model;
		}
		if ( null !== $provider_response_id ) {
			$sql     .= ', provider_response_id = %s';
			$values[] = $provider_response_id;
		}
		$sql     .= ' WHERE session_id = %s';
		$values[] = $session_id;

		return false !== $this->execute( $this->db()->prepare( $sql, ...$values ) );
	}

	public function delete_session( string $session_id ): bool {
		if ( null === $this->find_row( $session_id ) ) {
			return true;
		}
		return false !== $this->execute( $this->db()->prepare( 'DELETE FROM %i WHERE session_id = %s', $this->table_name(), $session_id ) );
	}

	public function update_title( string $session_id, string $title ): bool {
		if ( null === $this->find_row( $session_id ) ) {
			return false;
		}
		return false !== $this->execute( $this->db()->prepare( 'UPDATE %i SET title = %s, updated_gmt = %s WHERE session_id = %s', $this->table_name(), $title, self::now(), $session_id ) );
	}

	/* ---------------- Principal conversation store contract --------------- */

	public function create_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $context = 'chat' ): string {
		return $this->insert_session( self::uuid4(), $workspace, $owner, $agent_slug, $metadata, $context );
	}

	/** @inheritdoc */
	public function create_named_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array() ): string {
		return $this->insert_session( $session_id, $workspace, $owner, $agent_slug, $metadata, 'chat' );
	}

	/**
	 * @param array{type:string,key:string} $owner Conversation owner.
	 * @param array<mixed> $metadata Session metadata.
	 */
	private function insert_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug, array $metadata, string $context ): string {
		$owner         = $this->normalize_owner( $owner );
		$metadata_json = wp_json_encode( $metadata );
		if ( ! is_string( $metadata_json ) ) {
			return '';
		}
		$now = self::now();

		$inserted = $this->insert_row(
			array(
				'session_id'           => $session_id,
				'source_post_id'       => null,
				'owner_scope'          => self::owner_scope( $workspace, $owner ),
				'workspace_type'       => $workspace->workspace_type,
				'workspace_id'         => $workspace->workspace_id,
				'owner_type'           => $owner['type'],
				'owner_key'            => $owner['key'],
				'agent_slug'           => $agent_slug,
				'context'              => $context,
				'title'                => '',
				'messages'             => '[]',
				'metadata'             => $metadata_json,
				'provider'             => '',
				'model'                => '',
				'provider_response_id' => null,
				'token_id'             => isset( $metadata['token_id'] ) ? self::int_value( $metadata['token_id'] ) : null,
				'last_read_at'         => null,
				'expires_at'           => null,
				'created_gmt'          => $now,
				'updated_gmt'          => $now,
			)
		);

		return $inserted ? $session_id : '';
	}

	/** @return array<int,array<string,mixed>> */
	public function list_sessions_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, array $args = array() ): array {
		$owner            = $this->normalize_owner( $owner );
		$limit            = isset( $args['limit'] ) ? max( 1, self::int_value( $args['limit'] ) ) : 50;
		$offset           = isset( $args['offset'] ) ? max( 0, self::int_value( $args['offset'] ) ) : 0;
		$include_messages = ! empty( $args['include_messages'] );

		$sql    = 'SELECT * FROM %i WHERE owner_scope = %s';
		$values = array( $this->table_name(), self::owner_scope( $workspace, $owner ) );

		if ( isset( $args['agent_slug'] ) && '' !== $args['agent_slug'] ) {
			$sql     .= ' AND agent_slug = %s';
			$values[] = self::string_value( $args['agent_slug'] );
		}

		if ( isset( $args['context'] ) && '' !== $args['context'] ) {
			$sql     .= ' AND context = %s';
			$values[] = self::string_value( $args['context'] );
		}

		$sql     .= ' ORDER BY created_gmt DESC, id DESC LIMIT %d OFFSET %d';
		$values[] = $limit;
		$values[] = $offset;

		$sessions = array();
		foreach ( $this->fetch_rows( $this->db()->prepare( $sql, ...$values ) ) as $row ) {
			$session = $this->session_array( $row );
			if ( ! $include_messages ) {
				unset( $session['messages'] );
			}
			$sessions[] = $session;
		}

		return $sessions;
	}

	/** @return array<string,mixed>|null */
	public function get_recent_pending_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		$owner  = $this->normalize_owner( $owner );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $seconds ) );

		$sql    = 'SELECT * FROM %i WHERE owner_scope = %s AND context = %s AND created_gmt >= %s';
		$values = array( $this->table_name(), self::owner_scope( $workspace, $owner ), $context, $cutoff );
		if ( null !== $token_id ) {
			$sql     .= ' AND token_id = %d';
			$values[] = $token_id;
		}
		$sql .= ' ORDER BY created_gmt DESC, id DESC LIMIT 1';

		$row = $this->fetch_row( $this->db()->prepare( $sql, ...$values ) );
		if ( null === $row ) {
			return null;
		}

		$messages = $this->decode_messages( self::string_value( $row['messages'] ?? '' ) );

		// "Pending" = empty transcript or actively-locked session. An
		// undecodable transcript is never treated as empty.
		if ( array() === $messages || $this->lock_active( $row ) ) {
			return $this->session_array( $row );
		}

		return null;
	}

	/* ---------------------------- Lock contract --------------------------- */

	public function acquire_session_lock( string $session_id, int $ttl_seconds = 300 ): ?string {
		if ( '' === trim( $session_id ) ) {
			return null;
		}

		$token = self::uuid4();
		$now   = time();

		// One conditional UPDATE: it takes a free or expired lock and touches
		// nothing when an unexpired lock exists. Concurrent callers race here
		// and only one sees one affected row.
		$rows = $this->execute(
			$this->db()->prepare(
				'UPDATE %i SET lock_token = %s, lock_expires_at = %d WHERE session_id = %s AND lock_expires_at <= %d',
				$this->table_name(),
				$token,
				$now + max( 1, $ttl_seconds ),
				$session_id,
				$now
			)
		);

		return 1 === $rows ? $token : null;
	}

	public function release_session_lock( string $session_id, string $lock_token ): bool {
		if ( '' === $lock_token ) {
			return false;
		}
		$rows = $this->execute(
			$this->db()->prepare(
				"UPDATE %i SET lock_token = '', lock_expires_at = 0 WHERE session_id = %s AND lock_token = %s",
				$this->table_name(),
				$session_id,
				$lock_token
			)
		);

		return 1 === $rows;
	}

	/* ------------------------------ Migration ------------------------------ */

	/**
	 * Read the session copied from a given source post, if any.
	 *
	 * @phpstan-impure
	 * @param int $source_post_id Source `agents_api_session` post ID.
	 * @return array<string,mixed>|null
	 */
	public function get_session_by_source_post_id( int $source_post_id ): ?array {
		$row = $this->fetch_row( $this->db()->prepare( 'SELECT * FROM %i WHERE source_post_id = %d', $this->table_name(), $source_post_id ) );
		return null === $row ? null : $this->session_array( $row );
	}

	/**
	 * Insert an existing session verbatim, preserving its id and timestamps.
	 *
	 * Used by the posts-to-table migration. The raw stored transcript is copied
	 * byte-for-byte so an undecodable transcript stays undecodable rather than
	 * being turned into an empty history.
	 *
	 * @param array<string,mixed> $session        Session in the contract shape.
	 * @param string              $raw_messages   Stored transcript bytes.
	 * @param int|null            $token_id       Pending-dedup token id, if any.
	 * @param int                 $source_post_id Source post ID recorded for idempotency.
	 */
	public function import_session( array $session, string $raw_messages, ?int $token_id, int $source_post_id ): bool {
		$session_id = self::string_value( $session['session_id'] ?? '' );
		if ( '' === $session_id ) {
			return false;
		}
		$workspace     = WP_Agent_Workspace_Scope::from_parts( self::string_value( $session['workspace_type'] ?? '' ), self::string_value( $session['workspace_id'] ?? '' ) );
		$owner         = $this->normalize_owner(
			array(
				'type' => $session['owner_type'] ?? '',
				'key'  => $session['owner_key'] ?? '',
			)
		);
		$metadata_json = wp_json_encode( is_array( $session['metadata'] ?? null ) ? $session['metadata'] : array() );
		if ( ! is_string( $metadata_json ) ) {
			return false;
		}

		$provider_response_id = $session['provider_response_id'] ?? null;
		$last_read_at         = $session['last_read_at'] ?? null;
		$expires_at           = $session['expires_at'] ?? null;
		$now                  = self::now();
		$created              = self::string_value( $session['created_at'] ?? '' );
		$updated              = self::string_value( $session['updated_at'] ?? '' );

		return $this->insert_row(
			array(
				'session_id'           => $session_id,
				'source_post_id'       => $source_post_id > 0 ? $source_post_id : null,
				'owner_scope'          => self::owner_scope( $workspace, $owner ),
				'workspace_type'       => $workspace->workspace_type,
				'workspace_id'         => $workspace->workspace_id,
				'owner_type'           => $owner['type'],
				'owner_key'            => $owner['key'],
				'agent_slug'           => self::string_value( $session['agent_slug'] ?? '' ),
				'context'              => self::string_value( $session['context'] ?? 'chat' ),
				'title'                => self::string_value( $session['title'] ?? '' ),
				'messages'             => $raw_messages,
				'metadata'             => $metadata_json,
				'provider'             => self::string_value( $session['provider'] ?? '' ),
				'model'                => self::string_value( $session['model'] ?? '' ),
				'provider_response_id' => is_scalar( $provider_response_id ) ? (string) $provider_response_id : null,
				'token_id'             => $token_id,
				'last_read_at'         => is_scalar( $last_read_at ) ? (string) $last_read_at : null,
				'expires_at'           => is_scalar( $expires_at ) ? (string) $expires_at : null,
				'created_gmt'          => '' !== $created ? $created : $now,
				'updated_gmt'          => '' !== $updated ? $updated : $now,
			)
		);
	}

	/* ----------------------------- Internals ------------------------------ */

	private function db(): \wpdb {
		if ( $this->database instanceof \wpdb ) {
			return $this->database;
		}
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			throw new \RuntimeException( 'The table conversation store requires a WordPress database connection.' );
		}
		return $wpdb;
	}

	/**
	 * Insert one session row.
	 *
	 * Nullable text columns are written through NULLIF so an empty value is
	 * stored as SQL NULL; the nullable integers use a presence flag.
	 *
	 * @param array{session_id:string,source_post_id:int|null,owner_scope:string,workspace_type:string,workspace_id:string,owner_type:string,owner_key:string,agent_slug:string,context:string,title:string,messages:string,metadata:string,provider:string,model:string,provider_response_id:string|null,token_id:int|null,last_read_at:string|null,expires_at:string|null,created_gmt:string,updated_gmt:string} $row Row values.
	 */
	private function insert_row( array $row ): bool {
		$sql = 'INSERT INTO %i (session_id, source_post_id, owner_scope, workspace_type, workspace_id, owner_type, owner_key, agent_slug, context, title, messages, metadata, provider, model, provider_response_id, token_id, last_read_at, expires_at, created_gmt, updated_gmt)'
			. " VALUES (%s, NULLIF(%d, 0), %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, NULLIF(%s, ''), CASE WHEN %d = 1 THEN %d ELSE NULL END, NULLIF(%s, ''), NULLIF(%s, ''), %s, %s)";

		$result = $this->execute(
			$this->db()->prepare(
				$sql,
				$this->table_name(),
				$row['session_id'],
				$row['source_post_id'] ?? 0,
				$row['owner_scope'],
				$row['workspace_type'],
				$row['workspace_id'],
				$row['owner_type'],
				$row['owner_key'],
				$row['agent_slug'],
				$row['context'],
				$row['title'],
				$row['messages'],
				$row['metadata'],
				$row['provider'],
				$row['model'],
				$row['provider_response_id'] ?? '',
				null === $row['token_id'] ? 0 : 1,
				$row['token_id'] ?? 0,
				$row['last_read_at'] ?? '',
				$row['expires_at'] ?? '',
				$row['created_gmt'],
				$row['updated_gmt']
			)
		);
		return 1 === $result;
	}

	/**
	 * Run a prepared write.
	 *
	 * @param string|null $sql Prepared statement, or null when preparation failed.
	 * @return int|bool Rows affected, or false on failure.
	 */
	private function execute( ?string $sql ): int|bool {
		if ( null === $sql || '' === $sql ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Callers pass $wpdb->prepare() output.
		return $this->db()->query( $sql );
	}

	/**
	 * Fetch one row of a prepared SELECT.
	 *
	 * @param string|null $sql Prepared statement.
	 * @return array<string,mixed>|null
	 */
	private function fetch_row( ?string $sql ): ?array {
		$rows = $this->fetch_rows( $sql );
		return $rows[0] ?? null;
	}

	/**
	 * Fetch the rows of a prepared SELECT.
	 *
	 * @param string|null $sql Prepared statement.
	 * @return array<int,array<string,mixed>>
	 */
	private function fetch_rows( ?string $sql ): array {
		if ( null === $sql || '' === $sql ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Callers pass $wpdb->prepare() output.
		$results = $this->db()->get_results( $sql, ARRAY_A );

		$rows = array();
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			$row = array();
			foreach ( $result as $column => $value ) {
				$row[ (string) $column ] = $value;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/** @return array<string,mixed>|null */
	private function find_row( string $session_id ): ?array {
		if ( '' === trim( $session_id ) ) {
			return null;
		}
		return $this->fetch_row( $this->db()->prepare( 'SELECT * FROM %i WHERE session_id = %s', $this->table_name(), $session_id ) );
	}

	/**
	 * Export a session row in the contract shape shared with the CPT store.
	 *
	 * @param array<string,mixed> $row Raw table row.
	 * @return array<string,mixed>
	 */
	private function session_array( array $row ): array {
		$metadata_raw = self::string_value( $row['metadata'] ?? '' );
		$metadata     = '' !== $metadata_raw ? json_decode( $metadata_raw, true ) : array();
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}

		$owner_type = self::string_value( $row['owner_type'] ?? '' );
		if ( '' === $owner_type ) {
			$owner_type = self::OWNER_TYPE_USER;
		}
		$owner_key = self::string_value( $row['owner_key'] ?? '' );

		$context = self::string_value( $row['context'] ?? '' );
		if ( '' === $context ) {
			$context = 'chat';
		}

		$messages = $this->decode_messages( self::string_value( $row['messages'] ?? '' ) );

		$session = array(
			'session_id'           => self::string_value( $row['session_id'] ?? '' ),
			'workspace_type'       => self::string_value( $row['workspace_type'] ?? '' ),
			'workspace_id'         => self::string_value( $row['workspace_id'] ?? '' ),
			'owner_type'           => $owner_type,
			'owner_key'            => $owner_key,
			'user_id'              => self::OWNER_TYPE_USER === $owner_type ? (int) $owner_key : 0,
			'agent_slug'           => self::string_value( $row['agent_slug'] ?? '' ),
			'title'                => self::string_value( $row['title'] ?? '' ),
			'messages'             => is_wp_error( $messages ) ? null : $messages,
			'metadata'             => $metadata,
			'provider'             => self::string_value( $row['provider'] ?? '' ),
			'model'                => self::string_value( $row['model'] ?? '' ),
			'provider_response_id' => self::nullable_string( $row['provider_response_id'] ?? null ),
			'context'              => $context,
			'mode'                 => $context,
			'created_at'           => self::string_value( $row['created_gmt'] ?? '' ),
			'updated_at'           => self::string_value( $row['updated_gmt'] ?? '' ),
			'last_read_at'         => self::nullable_string( $row['last_read_at'] ?? null ),
			'expires_at'           => self::nullable_string( $row['expires_at'] ?? null ),
		);

		if ( is_wp_error( $messages ) ) {
			$session['messages_error'] = $messages->get_error_code();
		}

		return $session;
	}

	/**
	 * Decode a stored transcript.
	 *
	 * @return array<int,mixed>|\WP_Error Messages, or an error when the stored
	 *                                    content is not a JSON array.
	 */
	private function decode_messages( string $raw ): array|\WP_Error {
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'agents_conversation_transcript_undecodable', 'The stored conversation transcript could not be decoded.' );
		}

		return array_values( $decoded );
	}

	/** @param array<string,mixed> $row Raw table row. */
	private function lock_active( array $row ): bool {
		return '' !== self::string_value( $row['lock_token'] ?? '' ) && self::int_value( $row['lock_expires_at'] ?? 0 ) > time();
	}

	/**
	 * Coerce a caller-supplied owner into the canonical shape.
	 *
	 * @param array<string,mixed> $owner Raw owner.
	 * @return array{type:string,key:string}
	 */
	private function normalize_owner( array $owner ): array {
		$type = isset( $owner['type'] ) ? self::string_value( $owner['type'] ) : '';
		$type = '' !== $type ? $type : self::OWNER_TYPE_USER;
		$key  = isset( $owner['key'] ) ? self::string_value( $owner['key'] ) : '0';
		return array(
			'type' => $type,
			'key'  => $key,
		);
	}

	/**
	 * Fixed-length lookup key for one workspace + owner tuple.
	 *
	 * @param WP_Agent_Workspace_Scope      $workspace Workspace scope.
	 * @param array{type:string,key:string} $owner     Normalized owner.
	 */
	private static function owner_scope( WP_Agent_Workspace_Scope $workspace, array $owner ): string {
		return hash( 'sha256', (string) wp_json_encode( array( $workspace->workspace_type, $workspace->workspace_id, $owner['type'], $owner['key'] ) ) );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function nullable_string( mixed $value ): ?string {
		if ( null === $value || '' === $value || ! is_scalar( $value ) ) {
			return null;
		}
		return (string) $value;
	}

	private static function int_value( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_float( $value ) || is_string( $value ) || is_bool( $value ) ) {
			return (int) $value;
		}

		return 0;
	}

	private static function string_value( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function uuid4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		$data    = random_bytes( 16 );
		$data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
		$data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}
}
