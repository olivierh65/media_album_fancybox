<?php

namespace Drupal\media_album_fancybox\Controller;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Statement\FetchAs;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Drupal\views\Views;
use Drupal\views\ViewExecutable;

/**
 *
 */
class AlbumGalleryStatusController extends ControllerBase {

  /**
   *
   */
  public function status(Request $request, string $token): JsonResponse {
    $data = \Drupal::service('tempstore.private')
      ->get('album_gallery')
      ->get($token);

    if (!$data) {
      return new JsonResponse(['status' => 'waiting', 'progress' => 0]);
    }

    return new JsonResponse($data);
  }

  /**
   *
   */
  public function menuOpen(string $view_id, string $display_id, string $term_id): array {

    // Générer le token ici.
    $render_token = Crypt::randomBytesBase64(12);

    // Initialiser tempstore immédiatement.
    \Drupal::service('tempstore.private')
      ->get('album_gallery')
      ->set($render_token, [
        'status'   => 'waiting',
        'progress' => 0,
        'total'    => 0,
        'current'  => '',
      ]);

    return [
      '#theme'    => 'media_album_fancybox_page',
      '#attached' => [
        'library' => [
          $this->getFancyboxLibrary($view_id, $display_id),
          'media_album_fancybox/album_gallery_progress',
        ],
        'drupalSettings' => [
          'albumGalleryProgress' => [
            'token'     => $render_token,
            'enabled'   => TRUE,
            'renderUrl' => \Drupal::service('url_generator')->generateFromRoute(
            'media_album_fancybox.render',
            ['view_id' => $view_id, 'display_id' => $display_id, 'term_id' => $term_id],
            ['query' => ['token' => $render_token]]
            ),
          ],
        ],
      ],
    ];
  }

  /**
   * Manually execute the view query and populate results.
   *
   * Workaround for core issue where view execute() returns empty results
   * despite query returning rows.
   */
  protected function executeViewManually(ViewExecutable $view): void {
    $query = $view->build_info['query'] ?? NULL;
    if (!$query) {
      return;
    }

    try {
      $result = $query->execute();
      // Drupal >= 11.2 deprecates \PDO::FETCH_* constants in favor of the
      // FetchAs enum (drupal.org/node/3488338); the enum does not exist on
      // Drupal 10 / 11.0 / 11.1, hence the runtime check.
      if (enum_exists(FetchAs::class)) {
        $result->setFetchMode(FetchAs::ClassObject, 'Drupal\views\ResultRow');
      }
      else {
        $result->setFetchMode(\PDO::FETCH_CLASS, 'Drupal\views\ResultRow');
      }
      $view->result = iterator_to_array($result);
      array_walk($view->result, function ($row, $index) {
        $row->index = $index;
      });

      // Load entities (images, media, etc.)
      if (method_exists($view->query, 'loadEntities')) {
        $view->query->loadEntities($view->result);
      }

      // Update pager info if pager exists.
      if (!empty($view->pager)) {
        $view->pager->postExecute($view->result);
        $view->pager->updatePageInfo();
        $view->total_rows = $view->pager->getTotalItems();
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('album_gallery')->error('Manual view execution failed: @message', ['@message' => $e->getMessage()]);
      $view->result = [];
    }
  }

  /**
   * Resolves the Fancybox library matching the view style configuration.
   */
  private function getFancyboxLibrary(string $view_id, string $display_id): string {
    $view = Views::getView($view_id);
    if ($view && $view->setDisplay($display_id)) {
      $style = $view->display_handler->getOption('style');
      $version = (string) ($style['options']['fancybox']['version'] ?? '4');
      if ($version === '6') {
        return 'media_album_fancybox/fancybox_v6';
      }
    }

    return 'media_album_fancybox/fancybox_v4';
  }

  /**
   *
   */
  public function renderView(Request $request, string $view_id, string $display_id, string $term_id): JsonResponse {

    $render_token = $request->query->get('token', '');

    $view = Views::getView($view_id);
    if (!$view) {
      return new JsonResponse(['error' => 'View not found'], 404);
    }

    $view->setDisplay($display_id);
    $view->setArguments([$term_id]);
    $view->build();
    $this->executeViewManually($view);

    try {
      $view->style_plugin->setRenderToken($render_token);
      $build = $view->style_plugin->render();
    }
    catch (\Throwable $e) {
      $tempstore = \Drupal::service('tempstore.private')->get('album_gallery');

      // Écrire l'erreur dans tempstore pour que le polling JS l'affiche.
      $tempstore->set($render_token, [
        'status'  => 'error',
        'message' => $e->getMessage(),
      ]);

      \Drupal::logger('album_gallery')->error(
        'Error rendering view: @message', ['@message' => $e->getMessage()]
      );

      return new JsonResponse(['status' => 'error', 'error' => $e->getMessage()], 500);
    }

    $drupal_settings = $build['#attached']['drupalSettings'] ?? [];

    $html = (string) \Drupal::service('renderer')->renderRoot($build);

    return new JsonResponse([
      'status' => 'complete',
      'html'   => $html,
      'drupalSettings' => $drupal_settings,
    ]);
  }

  /**
   *
   */
  public function cleanup(Request $request, string $token): JsonResponse {
    \Drupal::service('tempstore.private')
      ->get('album_gallery')
      ->delete($token);

    return new JsonResponse(['status' => 'cleaned']);
  }

}
