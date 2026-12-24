<?php
/**
 * Idempotency guards and short-lived publish locks.
 *
 * @package WPXA
 */

namespace WPXA\Publish;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prevents duplicate draft/publish calls for the same WordPress post.
 */
final class Idempotency {

	/**
	 * Lock TTL in seconds.
	 */
	public const LOCK_TTL = 120;

	/**
	 * Whether the post already has a published X Article.
	 *
	 * @param int $post_id Post ID.
	 */
	public function is_published( int $post_id ): bool {
		$id     = Meta::get( $post_id, Meta::ARTICLE_ID );
		$status = Meta::get( $post_id, Meta::STATUS );
		return '' !== $id && Meta::STATUS_PUBLISHED === $status;
	}

	/**
	 * Whether a draft already exists for draft-mode runs.
	 *
	 * @param int $post_id Post ID.
	 */
	public function has_draft( int $post_id ): bool {
		$id     = Meta::get( $post_id, Meta::ARTICLE_ID );
		$status = Meta::get( $post_id, Meta::STATUS );
		return '' !== $id && Meta::STATUS_DRAFT_CREATED === $status;
	}

	/**
	 * Whether creating a new draft should be skipped for the given mode.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $mode    publish|draft.
	 * @return array{skip:bool,reason:string,can_publish_existing:bool}
	 */
	public function guard( int $post_id, string $mode ): array {
		$article_id = Meta::get( $post_id, Meta::ARTICLE_ID );
		$status     = Meta::get( $post_id, Meta::STATUS );

		if ( '' !== $article_id && Meta::STATUS_PUBLISHED === $status ) {
			return array(
				'skip'                 => true,
				'reason'               => 'already_published',
				'can_publish_existing' => false,
			);
		}

		if ( '' !== $article_id && Meta::STATUS_DRAFT_CREATED === $status ) {
			if ( 'draft' === $mode ) {
				return array(
					'skip'                 => true,
					'reason'               => 'draft_exists',
					'can_publish_existing' => false,
				);
			}
			// Mode publish with an existing draft: publish that draft, do not create another.
			return array(
				'skip'                 => false,
				'reason'               => 'publish_existing_draft',
				'can_publish_existing' => true,
			);
		}

		return array(
			'skip'                 => false,
			'reason'               => 'ok',
			'can_publish_existing' => false,
		);
	}

	/**
	 * Acquire a short lock. Returns false if already locked.
	 *
	 * @param int $post_id Post ID.
	 */
	public function acquire_lock( int $post_id ): bool {
		$now  = time();
		$lock = Meta::get( $post_id, Meta::LOCK );
		if ( '' !== $lock ) {
			$locked_at = (int) $lock;
			if ( $locked_at > 0 && ( $now - $locked_at ) < self::LOCK_TTL ) {
				return false;
			}
		}

		Meta::set( $post_id, Meta::LOCK, (string) $now );
		// Re-read to reduce race windows (best-effort without transactions).
		$check = Meta::get( $post_id, Meta::LOCK );
		return (string) $now === $check;
	}

	/**
	 * Release the lock.
	 *
	 * @param int $post_id Post ID.
	 */
	public function release_lock( int $post_id ): void {
		delete_post_meta( $post_id, Meta::LOCK );
	}
}
