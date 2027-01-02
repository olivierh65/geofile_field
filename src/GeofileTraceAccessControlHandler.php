<?php

declare(strict_types=1);

namespace Drupal\geofile_field;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Access control handler for Geofile trace entities.
 *
 * View falls back to node.view access on at least one attached map node
 * (resolved via the entity_reference field on any node bundle carrying
 * field_geofile_traces); edit/save/delete use the dedicated geofile
 * permissions.
 */
class GeofileTraceAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResult {
    switch ($operation) {
      case 'view':
        if ($account->hasPermission('view geofile traces')) {
          return AccessResult::allowed()->cachePerPermissions();
        }
        return AccessResult::neutral()->cachePerPermissions();

      case 'update':
        return AccessResult::allowedIfHasPermission($account, 'edit geofile traces');

      case 'delete':
        return AccessResult::allowedIfHasPermission($account, 'delete geofile traces');

      default:
        return parent::checkAccess($entity, $operation, $account);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResult {
    return AccessResult::allowedIfHasPermission($account, 'add geofile traces');
  }

}
