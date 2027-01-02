<?php

declare(strict_types=1);

namespace Drupal\geofile_field;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\geofile_field\Entity\GeofileTrace;

/**
 * Access control handler for Geofile trace entities.
 *
 * View is allowed with the dedicated permission, or falls back to
 * node.view access on at least one attached map node (resolved via the
 * entity_reference field on any node bundle carrying
 * field_geofile_traces). Edit/save/delete use the dedicated geofile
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
        if ($entity instanceof GeofileTrace && \Drupal::hasService('geofile_field.trace_manager')) {
          /** @var \Drupal\geofile_field\Service\TraceManager $manager */
          $manager = \Drupal::service('geofile_field.trace_manager');
          return AccessResult::allowedIf($manager->canViewTrace($entity, $account))
            ->cachePerPermissions()
            ->addCacheContexts(['user.node_grants:view'])
            ->addCacheTags(['geofile_trace:' . $entity->id(), 'node_list']);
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
