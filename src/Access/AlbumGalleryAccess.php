<?php

namespace Drupal\media_album_fancybox\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Access callback for the album gallery routes.
 */
class AlbumGalleryAccess {

  /**
   * Constructs an AlbumGalleryAccess object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entity_type_manager,
    protected Connection $database,
  ) {
  }

  /**
   * Checks access to the gallery of an event term.
   *
   * The gallery view lists the album nodes tagged with the term (and its
   * children) through taxonomy_index, so access is granted when the account
   * can view at least one of those album nodes.
   *
   * @param string $term_id
   *   The event term ID, or "all".
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function access(string $term_id, AccountInterface $account): AccessResultInterface {
    if ($term_id === 'all') {
      return AccessResult::allowedIfHasPermission($account, 'access content');
    }

    $term = $this->entity_type_manager->getStorage('taxonomy_term')->load($term_id);
    if (!$term instanceof TermInterface) {
      return AccessResult::forbidden('Unknown event term.')
        ->addCacheTags(['taxonomy_term_list']);
    }

    // The view argument is term_node_tid_depth: the term and its children.
    $tids = [$term->id()];
    $tree = $this->entity_type_manager->getStorage('taxonomy_term')
      ->loadTree($term->bundle(), $term->id());
    foreach ($tree as $child) {
      $tids[] = (int) $child->tid;
    }

    // taxonomy_index is the table the view argument queries (any term field
    // of the node, not only the event field).
    $nids = $this->database->select('taxonomy_index', 'ti')
      ->fields('ti', ['nid'])
      ->condition('ti.tid', $tids, 'IN')
      ->distinct()
      ->execute()
      ->fetchCol();

    $album_nids = [];
    if ($nids) {
      $album_nids = $this->entity_type_manager->getStorage('node')->getQuery()
        ->condition('type', 'media_album_av')
        ->condition('status', 1)
        ->condition('nid', $nids, 'IN')
        ->accessCheck(FALSE)
        ->execute();
    }

    $combined = AccessResult::neutral()
      ->addCacheTags(['node_list', 'taxonomy_term_list']);

    foreach ($this->entity_type_manager->getStorage('node')->loadMultiple($album_nids) as $album) {
      $album_access = $album->access('view', $account, TRUE);
      $combined = $combined->orIf($album_access);
      if ($album_access->isAllowed()) {
        return AccessResult::allowed()->addCacheableDependency($combined);
      }
    }

    return AccessResult::forbidden('No viewable album for this event.')
      ->addCacheableDependency($combined);
  }

}
