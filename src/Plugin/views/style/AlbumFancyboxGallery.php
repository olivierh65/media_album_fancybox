<?php

namespace Drupal\media_album_fancybox\Plugin\views\style;

use Drupal\media_album_av\Service\SecureTokenService;
use Drupal\Core\Form\FormStateInterface;
use Drupal\views\Plugin\views\style\StylePluginBase;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\media_album_av_common\Service\AlbumGroupingConfigService;
use Drupal\media_album_av_common\Service\CaptionFieldsProvider;
use Drupal\media_album_av_common\Service\DerivativePlacementService;
use Drupal\node\Entity\Node;
use Drupal\Component\Utility\Crypt;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\media_album_fancybox\Traits\ProcessAlbumTrait;

/**
 * Album Gallery style plugin.
 *
 * @ViewsStyle(
 *   id = "media_album_fancybox_gallery",
 *   title = @Translation("Album Fancybox Gallery"),
 *   help = @Translation("Displays albums with a Fancybox layout."),
 *   theme = "media_album_fancybox_gallery",
 *   display_types = {"normal"}
 * )
 */
class AlbumFancyboxGallery extends StylePluginBase {
  use ProcessAlbumTrait;

  /**
   * Get available image style options for the select list.
   */
  protected function getImageStyleOptions(): array {
    $options = [];
    $image_styles = \Drupal::entityTypeManager()->getStorage('image_style')->loadMultiple();
    foreach ($image_styles as $style) {
      $options[$style->id()] = $style->label() . ' (' . $style->id() . ')';
    }
    return $options;
  }

  /**
   * The file URL generator service.
   *
   * @var \Drupal\Core\File\FileUrlGeneratorInterface
   */
  protected FileUrlGeneratorInterface $fileUrlGenerator;

  /**
   * The grouping config service.
   *
   * @var \Drupal\media_album_av_common\Service\AlbumGroupingConfigService
   */
  protected AlbumGroupingConfigService $groupingConfigService;


  /**
   * The derivative placement service (av_common placement policy).
   *
   * @var \Drupal\media_album_av_common\Service\DerivativePlacementService
   */
  protected DerivativePlacementService $derivativePlacement;

  /**
   * The shared caption fields provider (caption resolution).
   *
   * @var \Drupal\media_album_av_common\Service\CaptionFieldsProvider
   */
  protected CaptionFieldsProvider $captionFieldsProvider;

  /**
   * The secure token service (replaces deprecated generateTokenStatic()).
   *
   * @var \Drupal\media_album_av\Service\SecureTokenService
   */
  protected SecureTokenService $secureTokenService;


  /**
   * {@inheritdoc}
   */
  protected $usesRowPlugin = TRUE;

  /**
   * {@inheritdoc}
   */
  protected $usesGrouping = TRUE;

  /**
   * Does the style plugin for itself support to add fields to its output.
   *
   * This option only makes sense on style plugins without row plugins, like
   * for example table.
   *
   * @var bool
   */
  protected $usesFields = FALSE;


  protected string $renderToken = '';

  /**
   * Constructs an AlbumFancyboxGallery style plugin instance.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\Core\File\FileUrlGeneratorInterface $file_url_generator
   *   The file URL generator service.
   * @param \Drupal\media_album_av_common\Service\AlbumGroupingConfigService $grouping_config_service
   *   The album grouping config service.
   * @param \Drupal\media_album_av_common\Service\DerivativePlacementService $derivative_placement
   *   The derivative placement service (av_common, no S3 dependency).
   * @param \Drupal\media_album_av_common\Service\CaptionFieldsProvider $caption_fields_provider
   *   The shared caption fields provider.
   * @param \Drupal\media_album_av\Service\SecureTokenService $secure_token_service
   *   The secure token service.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, FileUrlGeneratorInterface $file_url_generator, AlbumGroupingConfigService $grouping_config_service, DerivativePlacementService $derivative_placement, CaptionFieldsProvider $caption_fields_provider, SecureTokenService $secure_token_service) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->fileUrlGenerator = $file_url_generator;
    $this->groupingConfigService = $grouping_config_service;
    $this->derivativePlacement = $derivative_placement;
    $this->captionFieldsProvider = $caption_fields_provider;
    $this->secureTokenService = $secure_token_service;
  }

  /**
   * Creates an instance of the AlbumFancyboxGallery style plugin.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
        $configuration,
        $plugin_id,
        $plugin_definition,
        $container->get('file_url_generator'),
        $container->get('media_album_av_common.album_grouping_config'),
        $container->get('media_album_av_common.derivative_placement'),
        $container->get('media_album_av_common.caption_fields'),
        $container->get('media_album_av.secure_token')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions() {
    $options = parent::defineOptions();

    $options['image'] = [
      'default' => [
        'image_field' => NULL,
        'title_field' => NULL,
        'author_field' => NULL,
        'description_field' => NULL,
        'url_field' => NULL,
      ],
    ];

    $options['fancybox'] = [
      'default' => [
        'version' => '4',
        'preload' => 1,
        'video_preload_count' => 1,
        'video_preload' => 'metadata',
      ],
    ];
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {
    parent::buildOptionsForm($form, $form_state);

    if (isset($form['grouping']) && is_array($form['grouping'])) {
      // Limit to five grouping levels.
      $form['grouping'] = array_slice($form['grouping'], 0, 5, TRUE);
    }

    // Get available fields from the view, excluding hidden fields.
    [$fields_text, $fields_media, $fields_taxo] = $this->getTextAndMediaFields();

    // Field for the image.
    $form['image'] = [
      '#type' => 'details',
      '#title' => $this->t('Image settings'),
      '#description' => $this->t('Configure the image settings for the album gallery.'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['image']['image_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Image field'),
      '#options' => $fields_media,
      '#default_value' => $this->options['image']['image_field'],
      '#required' => TRUE,
    ];

    $form['image']['image_url_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Image URL mode'),
      '#description' => $this->t('How to generate the full image URL. "derivative" = image style derivative (on-demand generation). "original" = secure proxy URL (no derivative, original file via /media/secure/{fid}). "secure_style" = secure image style proxy (/media/secure/style/{style}/{fid}).'),
      '#options' => [
        'derivative' => $this->t('Derivative (image style, on-demand generation)'),
        'original' => $this->t('Original file (secure proxy, no derivative)'),
        'secure_style' => $this->t('Secure image style proxy (on-demand, via proxy)'),
      ],
      '#default_value' => $this->options['image']['image_url_mode'] ?? 'derivative',
      '#required' => TRUE,
    ];

    $form['image']['captions'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Display captions'),
      '#default_value' => $this->options['image']['captions'] ?? TRUE,
      '#description' => $this->t('Display captions for images.'),
    ];

    // Field for the title.
    $form['image']['title_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Title field'),
      '#options' => ['' => $this->t('- None -')] + $fields_text,
      '#default_value' => $this->options['image']['title_field'],
      '#required' => FALSE,
    ];

    $form['image']['description_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Description field'),
      '#options' => ['' => $this->t('- None -')] + $fields_text,
      '#default_value' => $this->options['image']['description_field'],
      '#required' => FALSE,
    ];
    // Field for the author.
    $form['image']['author_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Author field'),
      '#options' => ['' => $this->t('- None -')] + $fields_taxo,
      '#default_value' => $this->options['image']['author_field'],
    ];

    $form['fancybox'] = [
      '#type' => 'details',
      '#title' => $this->t('Fancybox settings'),
      '#description' => $this->t('Configure the Fancybox lightbox behaviour.'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];

    $form['fancybox']['version'] = [
      '#type' => 'select',
      '#title' => $this->t('Fancybox version'),
      '#description' => $this->t('Choose the Fancybox library version to load. Version 6 provides the modular plugin API.'),
      '#options' => [
        '4' => $this->t('Version 4 (4.0.31)'),
        '6' => $this->t('Version 6 (6.1.15)'),
      ],
      '#default_value' => (string) ($this->options['fancybox']['version'] ?? '4'),
      '#required' => TRUE,
    ];

    $form['fancybox']['preload'] = [
      '#type' => 'number',
      '#title' => $this->t('Image preload (neighbours)'),
      '#description' => $this->t('Number of next/previous IMAGES loaded in advance when the lightbox is opened. Use 0 to disable preloading. Videos are handled separately below.'),
      '#default_value' => $this->options['fancybox']['preload'] ?? 1,
      '#min' => 0,
      '#max' => 20,
      '#step' => 1,
      '#required' => TRUE,
    ];

    $form['fancybox']['video_preload_count'] = [
      '#type' => 'number',
      '#title' => $this->t('Video preload (neighbours)'),
      '#description' => $this->t('Number of next/previous VIDEOS prepared in advance. Only metadata is fetched (faststart required, no heavy download). Use 0 to disable video preloading.'),
      '#default_value' => $this->options['fancybox']['video_preload_count'] ?? 1,
      '#min' => 0,
      '#max' => 20,
      '#step' => 1,
      '#required' => TRUE,
    ];

    $form['fancybox']['video_preload'] = [
      '#type' => 'select',
      '#title' => $this->t('Video preload mode'),
      '#description' => $this->t('How much of each video is preloaded. "Metadata" loads only duration/dimensions (fast, recommended). "Auto" lets the browser decide. "None" loads nothing until play.'),
      '#options' => [
        'metadata' => $this->t('Metadata only (recommended)'),
        'auto' => $this->t('Auto (browser decides)'),
        'none' => $this->t('None (load on play)'),
      ],
      '#default_value' => $this->options['fancybox']['video_preload'] ?? 'metadata',
      '#required' => TRUE,
    ];
  }

  /**
   *
   */
  public function setRenderToken(string $token): void {
    $this->renderToken = $token;
  }

  /**
   * {@inheritdoc}
   */
  public function render() {
    $id = rand();

    // Token unique pour ce rendu — permet au JS de poller l'avancement.
    $render_token = $this->renderToken;
    $tempstore    = \Drupal::service('tempstore.private')->get('album_gallery');

    // Phase initiale — requête SQL Views déjà exécutée.
    $total_rows = count($this->view->result);
    if ($tempstore && !empty($render_token)) {
      $tempstore->set($render_token, [
        'status'   => 'processing',
        'phase'    => 'starting',
        'message'  => 'Démarrage...',
        'progress' => 2,
        'detail'   => $total_rows . ' résultats SQL',
      ]);
    }

    ['width' => $max_width, 'height' => $max_height] = $this->getImageStyleDimensions('medium');

    $fancybox_version = (string) ($this->options['fancybox']['version'] ?? '4');
    $fancybox_library = $fancybox_version === '6'
      ? 'media_album_fancybox/fancybox_v6'
      : 'media_album_fancybox/fancybox_v4';

    $build = [
      '#theme' => $this->themeFunctions(),
      '#view' => $this->view,
      '#options' => $this->options,
      '#rows' => [],
      '#attributes' => [
        'class' => ['album-fancybox-gallery', 'fancybox-init'],
      ],
      '#attached' => [
        'library' => [
          $fancybox_library,
        ],
        'drupalSettings' => [
          'settings' => [
            'albumFancybox' => [
              'inline' => FALSE,
              'galleryId' => $id,
              'version' => $fancybox_version,
              'preload' => (int) ($this->options['fancybox']['preload'] ?? 1),
              'video_preload_count' => (int) ($this->options['fancybox']['video_preload_count'] ?? 1),
              'video_preload' => $this->options['fancybox']['video_preload'] ?? 'metadata',
              'thumbnail_width' => $max_width,
              'thumbnail_height' => $max_height,
              'albums_settings' => [],
            ],
          ],
          // Token transmis au JS pour le polling.
          'albumGalleryProgress' => [
            'token'   => $render_token,
            'enabled' => TRUE,
          ],
        ],
      ],
    ];

    // Vérifier si NID est présent dans les résultats.
    $nid_field = $this->getNidFieldName();

    if ($nid_field) {
      $build['#groups'] = $this->renderWithPerNodeGrouping(
      $nid_field,
      $build,
      $build['#attached']['drupalSettings']['settings']['albumFancybox']['albums_settings'],
      $render_token
      );
    }
    else {
      $grouped_rows     = $this->renderGrouping($this->view->result, $this->options['grouping'], FALSE);
      $build['#groups'] = $this->processGroupRecursive(
      $grouped_rows,
      $build,
      $build['#attached']['drupalSettings']['settings']['albumFancybox']['albums_settings'],
      );
    }

    $build['#groups'] = $this->filterEmptyGroups($build['#groups']);
    $build['#groups'] = $this->sortGroupsByNodeGrouping($build['#groups'], $nid_field);

    if ($tempstore && !empty($render_token)) {
      $tempstore->set($render_token, [
        'status'   => 'processing',
        'phase'    => 'rendering',
        'message'  => 'Rendu final...',
        'progress' => 95,
        'detail'   => 'Génération du HTML...',
      ]);
    }

    foreach ($build['#attached']['drupalSettings']['settings']['albumFancybox']['albums_settings']['plugins'] ?? [] as $plugin_name => $plugin) {
      $build['#attached']['library'][] = $plugin;
    }

    $build['#options'] += ['captions' => $this->options['image']['captions'] ?? TRUE];

    $render_id = Crypt::randomBytesBase64(8);
    $account   = \Drupal::currentUser();
    $s_token   = $this->secureTokenService->generateToken($render_id, $account);
    $this->injectSecurityTokens($build['#groups'], $s_token, $render_id);

    $build['#cache']['contexts'][] = 'user';

    // Marquer comme terminé.
    $tempstore->set($render_token, [
      'status'   => 'complete',
      'progress' => 100,
      'message'  => 'Terminé',
    ]);

    unset($this->view->row_index);
    return $build;
  }

  /**
   * Inject security tokens recursively into the groups structure.
   *
   * @param array $groups
   *   The groups array to process.
   * @param string $s_token
   *   The generated HMAC token.
   * @param string $render_id
   *   The random render ID.
   */
  private function injectSecurityTokens(array &$groups, string $s_token, string $render_id) {
    foreach ($groups as &$group) {
      // On injecte les tokens au niveau du groupe.
      $group['s_token'] = $s_token;
      $group['s_id'] = $render_id;

      // Si le groupe contient des albums, on les marque aussi.
      if (!empty($group['albums'])) {
        foreach ($group['albums'] as &$album) {
          $album['s_token'] = $s_token;
          $album['s_id'] = $render_id;
        }
      }

      // Si on a des sous-groupes, on descend d'un niveau (récursivité)
      if (!empty($group['subgroups'])) {
        $this->injectSecurityTokens($group['subgroups'], $s_token, $render_id);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateOptionsForm(&$form, FormStateInterface $form_state) {
    parent::validateOptionsForm($form, $form_state);

    $image_field = $form_state->getValue(['style_options', 'image', 'image_field']);
    $handlers = $this->displayHandler->getHandlers('field');

    if (empty($image_field) || !isset($handlers[$image_field])) {
      $form_state->setErrorByName('image_field', $this->t('You must select a valid image/media field.'));
      return;
    }

    // Utiliser getTextAndMediaFields() qui gère correctement les relations
    // pour déterminer l'entité cible et le type du champ.
    [$fields_text, $fields_media, $fields_taxo] = $this->getTextAndMediaFields();

    // Le champ image doit être soit un champ image natif, soit un champ
    // entity_reference vers media (ceux dans $fields_media).
    $is_valid = FALSE;

    // 1. Champ image natif sur l'entité de base
    if (isset($fields_text[$image_field])) {
      // Ce n'est pas un champ texte, vérifier si c'est un champ image
      $entity_type = $this->view->storage->get('base_table');
      if ($entity_type === 'node_field_data') {
        $entity_type = 'node';
      }
      elseif ($entity_type === 'media_field_data') {
        $entity_type = 'media';
      }
      $bundle = $this->view->display_handler->getOption('filters')['type']['value'] ?? NULL;
      if (is_array($bundle)) {
        $bundle = reset($bundle);
      }
      if ($entity_type && $bundle) {
        $field_definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions($entity_type, $bundle);
        if (isset($field_definitions[$image_field])) {
          $field_def = $field_definitions[$image_field];
          if ($field_def->getType() === 'image') {
            $is_valid = TRUE;
          }
        }
      }
    }

    // 2. Champ entity_reference vers media (géré par getTextAndMediaFields avec relations)
    if (isset($fields_media[$image_field])) {
      $is_valid = TRUE;
    }

    if (!$is_valid) {
      $form_state->setErrorByName('image_field', $this->t('The selected field must be an image or a media reference.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitOptionsForm(&$form, FormStateInterface $form_state) {
    parent::submitOptionsForm($form, $form_state);

    // Keep only supported Fancybox versions.
    $version = (string) $form_state->getValue(['style_options', 'fancybox', 'version']);
    $form_state->setValue(
      ['style_options', 'fancybox', 'version'],
      in_array($version, ['4', '6'], TRUE) ? $version : '4'
    );

    // Store the preload value as an integer to match the config schema.
    $preload = $form_state->getValue(['style_options', 'fancybox', 'preload']);
    if ($preload !== NULL && $preload !== '') {
      $form_state->setValue(['style_options', 'fancybox', 'preload'], (int) $preload);
    }
    $video_preload_count = $form_state->getValue(['style_options', 'fancybox', 'video_preload_count']);
    if ($video_preload_count !== NULL && $video_preload_count !== '') {
      $form_state->setValue(['style_options', 'fancybox', 'video_preload_count'], (int) $video_preload_count);
    }

    // Keep only supported video preload modes.
    $video_preload = (string) $form_state->getValue(['style_options', 'fancybox', 'video_preload']);
    $form_state->setValue(
      ['style_options', 'fancybox', 'video_preload'],
      in_array($video_preload, ['metadata', 'auto', 'none'], TRUE) ? $video_preload : 'metadata'
    );

    // Debug: Log what we're trying to save.
    $values = $form_state->getValues();
    \Drupal::logger('album_fancybox_gallery')->info('Form values: @values', [
      '@values' => json_encode($values['style_options']['grouping'] ?? []),
    ]);
  }

  /**
   * Recursively filter out empty groups and albums without medias.
   *
   * Removes groups that have no albums with medias and no non-empty subgroups.
   * Also filters albums that have no medias.
   *
   * @param array $groups
   *   The groups array to filter.
   *
   * @return array
   *   Filtered groups array with empty groups/albums removed.
   */
  private function filterEmptyGroups(array $groups) {
    $filtered = [];

    foreach ($groups as $group) {
      // Filter albums: keep only those with medias.
      $filtered_albums = [];
      if (!empty($group['albums'])) {
        foreach ($group['albums'] as $album) {
          if (!empty($album['medias'])) {
            $filtered_albums[] = $album;
          }
        }
      }

      // Recursively filter subgroups.
      $filtered_subgroups = [];
      if (!empty($group['subgroups'])) {
        $filtered_subgroups = $this->filterEmptyGroups($group['subgroups']);
      }

      // Only keep the group if it has albums with medias OR non-empty subgroups.
      if (!empty($filtered_albums) || !empty($filtered_subgroups)) {
        $group['albums'] = $filtered_albums;
        $group['subgroups'] = $filtered_subgroups;
        $filtered[] = $group;
      }
    }

    return $filtered;
  }

  /**
   * {@inheritdoc}
   * Override to ensure the value used for grouping is a
   * simple string, thus avoiding the 'TypeError' caused by using a
   * Markup object as an array key.
   */
  public function renderGrouping($records, $groupings = [], $group_rendered = NULL) {

    if ($group_rendered === NULL) {
      $group_rendered = FALSE;
    }

    return parent::renderGrouping($records, $groupings, $group_rendered);
  }

  /**
   * {@inheritdoc}
   * Force FALSE pour éviter le rendu des field handlers même avec row plugin fields.
   */
  public function usesFields() {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   * Override pour récupérer la valeur du champ directement depuis l'entité,
   * sans passer par le pipeline de rendu Views (renderFields).
   * Délègue à getFieldValue() qui implémente déjà cette logique.
   */
  public function getField($index, $field) {
    return (string) $this->getFieldValue($index, $field);
  }

  /**
   * Sort groups by node grouping configuration using terms_rendered.
   *
   * @param array $groups
   *   The groups to sort.
   * @param string|null $nid_field
   *   The NID field name from the view.
   *
   * @return array
   *   The sorted groups.
   */
  protected function sortGroupsByNodeGrouping(array $groups, ?string $nid_field): array {
    if (empty($groups) || !$nid_field) {
      return $groups;
    }

    // Group by nid from albums and recurse into subgroups.
    $nid_to_config = [];

    // Collect all NIDs from albums to build configuration map once.
    $this->collectNidsForConfiguration($groups, $nid_to_config);

    // Plusieurs albums affichés : utiliser la hiérarchie globale définie
    // dans les settings de media_album_av (un album peut avoir sa propre
    // hiérarchie, inadaptée au regroupement de plusieurs albums).
    if (count($nid_to_config) > 1
      && !empty($this->groupingConfigService->getMultiAlbumGroupingFields())) {
      return $this->sortGroupsRecursive(
        $groups,
        [],
        $this->groupingConfigService->getMultiAlbumGroupingTermOrder()
      );
    }

    // Sort the groups using the per-album configuration.
    return $this->sortGroupsRecursive($groups, $nid_to_config);
  }

  /**
   * Collect NIDs from groups for configuration loading.
   *
   * @param array $groups
   *   The groups to collect from.
   * @param array &$nid_to_config
   *   Map to populate with NID => configuration.
   */
  private function collectNidsForConfiguration(array $groups, array &$nid_to_config) {
    foreach ($groups as $group) {
      // Collect NIDs from albums.
      if (!empty($group['albums'])) {
        foreach ($group['albums'] as $album) {
          if (!empty($album['nid']) && !isset($nid_to_config[$album['nid']])) {
            $node = Node::load($album['nid']);
            if ($node) {
              $nid_to_config[$album['nid']] = $this->groupingConfigService->getAlbumGroupingFieldsConfig($node);
            }
          }
        }
      }

      // Recurse into subgroups.
      if (!empty($group['subgroups'])) {
        $this->collectNidsForConfiguration($group['subgroups'], $nid_to_config);
      }
    }
  }

  /**
   * Recursively sort groups using node configuration.
   *
   * @param array $groups
   *   The groups to sort.
   * @param array $nid_to_config
   *   Map of NID => configuration.
   * @param string[] $priority_term_order
   *   Ordre de termes prioritaire (hiérarchie multi-albums), optionnel.
   *
   * @return array
   *   The sorted groups.
   */
  private function sortGroupsRecursive(array $groups, array $nid_to_config, array $priority_term_order = []): array {
    // First, collect the NID for this level (from first album if any).
    $nid = NULL;
    foreach ($groups as $group) {
      if (!empty($group['albums'])) {
        foreach ($group['albums'] as $album) {
          if (!empty($album['nid'])) {
            $nid = $album['nid'];
            break 2;
          }
        }
      }
    }

    // Get the configuration for this NID.
    $config = $nid && isset($nid_to_config[$nid]) ? $nid_to_config[$nid] : [];

    // Build config_order: a map where each term label gets its position in the config.
    // For each level in config, we use the order of terms_rendered.
    $config_order = [];
    $position = 0;
    foreach ($config as $level => $field_config) {
      if (!empty($field_config['terms_rendered'])) {
        // terms_rendered maintains the order of term IDs.
        foreach ($field_config['terms_rendered'] as $rendered_label) {
          $config_order[$rendered_label] = $position++;
        }
      }
    }
    // Ordre multi-albums prioritaire (settings globaux).
    foreach ($priority_term_order as $rendered_label) {
      $config_order[$rendered_label] = $position++;
    }

    // Build two arrays: positioned and unpositioned groups.
    $positioned = [];
    $unpositioned = [];

    foreach ($groups as $group) {
      $title = trim(strip_tags($group['title'] ?? ''));

      if (isset($config_order[$title])) {
        // Position this group at its configured position. Several albums can
        // share the same group title (e.g. same Event Group): merge them
        // instead of overwriting the previous one.
        $pos = $config_order[$title];
        $positioned[$pos] = isset($positioned[$pos])
          ? $this->mergeGroups($positioned[$pos], $group)
          : $group;
      }
      else {
        // Groups not in config go to unpositioned.
        $unpositioned[] = $group;
      }
    }

    // Sort positioned by position.
    ksort($positioned);

    // Merge: positioned groups first (in order), then unpositioned (alphabetical).
    usort($unpositioned, function ($a, $b) {
      $title_a = trim(strip_tags($a['title'] ?? ''));
      $title_b = trim(strip_tags($b['title'] ?? ''));
      return strcmp($title_a, $title_b);
    });

    $sorted = array_merge($positioned, $unpositioned);

    // Recursively sort subgroups.
    foreach ($sorted as &$group) {
      if (!empty($group['subgroups'])) {
        $group['subgroups'] = $this->sortGroupsRecursive($group['subgroups'], $nid_to_config, $priority_term_order);
      }
    }

    return $sorted;
  }

  /**
   * Merge two groups with the same title (same taxonomy term).
   *
   * Albums and subgroups coming from different album hierarchies are
   * appended, and subgroups with the same title are merged recursively.
   */
  private function mergeGroups(array $base, array $extra): array {
    $base['albums'] = array_merge($base['albums'] ?? [], $extra['albums'] ?? []);
    $base['subgroups'] = $this->mergeSubgroups($base['subgroups'] ?? [], $extra['subgroups'] ?? []);
    return $base;
  }

  /**
   * Merge subgroup lists by title, recursively.
   */
  private function mergeSubgroups(array $base, array $extra): array {
    $merged = [];
    foreach (array_merge($base, $extra) as $subgroup) {
      $title = (string) ($subgroup['title'] ?? '');
      if (!isset($merged[$title])) {
        $merged[$title] = $subgroup;
        continue;
      }
      $merged[$title] = $this->mergeGroups($merged[$title], $subgroup);
    }
    return array_values($merged);
  }

  /**
   * Render results grouping by NID first, then by each node's specific grouping config.
   *
   * @param string $nid_field
   *   The field name/key for NID in the view results.
   * @param array &$build
   *   The build array.
   * @param array &$album_settings
   *   The album settings reference.
   *
   * @return array
   *   The merged groups from all nodes.
   */
  protected function renderWithPerNodeGrouping($nid_field, array &$build, array &$album_settings, string $render_token = '') {

    $tempstore = !empty($render_token)
    ? \Drupal::service('tempstore.private')->get('album_gallery')
    : NULL;

    // ÉTAPE 1 : Groupement manuel par NID + collecte des MIDs depuis les
    // propriétés SQL de la row (déjà dans le résultat, zéro requête).
    if ($tempstore) {
      $tempstore->set($render_token, [
        'status'  => 'processing',
        'phase'   => 'grouping',
        'message' => 'Analyse des albums...',
        'progress' => 5,
      ]);
    }

    $grouped_by_nid = [];
    $all_mids       = [];

    foreach ($this->view->result as $index => $row) {
      $nid = $row->nid ?? ($row->_entity?->id() ?? NULL);
      if (!$nid) {
        continue;
      }

      $grouped_by_nid[$nid]['rows'][$index] = $row;

      // Le MID est déjà dans la row grâce au JOIN SQL de Views.
      $mid_key = 'media_field_data_node__field_media_album_av_media_mid';
      $mid = $row->$mid_key ?? NULL;
      if ($mid) {
        $all_mids[(int) $mid] = (int) $mid;
        $grouped_by_nid[$nid]['mids'][(int) $mid] = (int) $mid;
      }
    }

    $total      = count($grouped_by_nid);
    $total_mids = count($all_mids);

    // Plusieurs albums : une seule hiérarchie globale s'applique à tous
    // (définie dans les settings de media_album_av).
    $multi_grouping_fields = $total > 1
      ? $this->groupingConfigService->getMultiAlbumGroupingFields()
      : [];

    // Mettre à jour avec les totaux maintenant connus.
    if ($tempstore) {
      $tempstore->set($render_token, [
        'status'       => 'processing',
        'phase'        => 'loading_media',
        'message'      => 'Chargement des médias...',
        'progress'     => 10,
        'total_albums' => $total,
        'total_medias' => $total_mids,
        'processed'    => 0,
        'total'        => $total,
        'current'      => '',
        'detail'       => $total . ' albums, ' . $total_mids . ' médias',
      ]);
    }

    // ÉTAPE 2 : Charger TOUS les médias en une seule requête.
    $all_media_entities = !empty($all_mids)
      ? \Drupal::entityTypeManager()->getStorage('media')->loadMultiple($all_mids)
      : [];

    if ($tempstore) {
      $tempstore->set($render_token, [
        'status'       => 'processing',
        'phase'        => 'processing_albums',
        'message'      => 'Préparation des albums...',
        'progress'     => 15,
        'total_albums' => $total,
        'total_medias' => $total_mids,
        'processed'    => 0,
        'total'        => $total,
        'current'      => '',
        'detail'       => $total_mids . ' médias chargés',
      ]);
    }

    // ÉTAPE 3 : Traiter chaque album.
    $all_groups = [];
    $processed  = 0;

    foreach ($grouped_by_nid as $nid => $nid_data) {
      $rows = $nid_data['rows'];
      if (empty($rows)) {
        continue;
      }

      // Node déjà chargé par Views dans _entity — pas de Node::load().
      $first_row = reset($rows);
      $node = $first_row->_entity ?? NULL;
      if (!$node) {
        continue;
      }

      $processed++;
      $album_media_count = count($nid_data['mids'] ?? []);
      // Écrire la progression dans tempstore.
      if ($tempstore) {
        $tempstore->set($render_token, [
          'status'       => 'processing',
          'phase'        => 'processing_albums',
          'message'      => 'Traitement album ' . $processed . '/' . $total,
          'progress'     => 15 + round($processed / $total * 75),
          'total_albums' => $total,
          'total_medias' => $total_mids,
          'processed'    => $processed,
          'total'        => $total,
          'current'      => $node->label(),
          'detail'       => $album_media_count . ' médias',
        ]);
      }

      // Médias de cet album indexés par MID pour lookup rapide dans les sous-groupes.
      // Filtrer par droits d'accès (colonnes allowed_roles/allowed_users dans la row).
      $account = \Drupal::currentUser();
      $album_medias = [];
      foreach ($rows as $row) {
        $mid = $row->media_field_data_node__field_media_album_av_media_mid ?? NULL;
        if ($mid && isset($all_media_entities[(int) $mid])) {
          // Vérifier l'accès via les colonnes de la row, puis via les
          // règles de délivrance des fichiers (média visible OU album
          // visible) : sans cela, un album entier auquel l'utilisateur
          // n'a pas accès est rendu avec des couvertures/items en 403
          // (cadres et titres vides en frontend).
          $media_entity = $all_media_entities[(int) $mid];
          if ($this->hasMediaAccessFromRow($row)
            && $this->canViewMediaInAlbum($media_entity, $node, $account)) {
            $album_medias[(int) $mid] = $media_entity;
          }
        }
      }

      // ÉTAPE 4 : Sous-groupement spécifique à ce node (ou hiérarchie
      // globale quand plusieurs albums sont affichés).
      $node_grouping_fields = !empty($multi_grouping_fields)
        ? $multi_grouping_fields
        : $this->groupingConfigService->getAlbumGroupingFields($node);

      if (!empty($node_grouping_fields)) {
        // Groupement par champs de taxonomie du média.
        // On groupe manuellement pour éviter renderGrouping avec rendered=TRUE.
        $grouping = $this->groupingConfigService->convertFieldsToViewGrouping($node_grouping_fields, FALSE);
        $album_groups_raw = $this->renderGrouping($rows, $grouping, FALSE);
        $album_groups_raw = $this->resolveGroupLabels($album_groups_raw);
        $album_groups_processed = $this->processGroupRecursive(
        $album_groups_raw,
        $build,
        $album_settings,
        0,
        0,
        $album_medias
        );
      }
      elseif (!empty($this->options['grouping'])) {
        // Fallback pour les albums sans configuration de groupement propre
        // (ex. album_multimedia) : utiliser le groupement défini sur la vue.
        $album_groups_raw = $this->renderGrouping($rows, $this->options['grouping'], FALSE);
        $album_groups_raw = $this->resolveGroupLabels($album_groups_raw);
        $album_groups_processed = $this->processGroupRecursive(
        $album_groups_raw,
        $build,
        $album_settings,
        0,
        0,
        $album_medias
        );
      }
      else {
        // Pas de sous-groupement : un seul groupe = tout l'album.
        $album_groups_processed = $this->processGroupRecursive(
        [['group' => $node->label(), 'level' => 0, 'rows' => $rows]],
        $build,
        $album_settings,
        0,
        0,
        $album_medias
        );
      }

      if (!empty($album_groups_processed)) {
        $all_groups = array_merge($all_groups, $album_groups_processed);
      }
    }

    if ($tempstore) {
      $tempstore->set($render_token, [
        'status'       => 'processing',
        'phase'        => 'finalizing',
        'message'      => 'Finalisation...',
        'progress'     => 90,
        'total_albums' => $total,
        'total_medias' => $total_mids,
        'processed'    => $processed,
        'total'        => $total,
        'current'      => '',
        'detail'       => 'Tri et sécurisation...',
      ]);
    }

    return $all_groups;
  }

  /**
   * Whether a media belongs in the generated list for this account.
   *
   * Delegates to the shared media_album_av_common.album_media_access
   * service (per-link restrictions + published media); falls back to
   * the plain node->link->media cascade when the service is unavailable.
   * Album containers are often not directly viewable by members, so
   * node/media `view` access must not gate the frontend list.
   */
  protected function canViewMediaInAlbum($media, $node, $account): bool {
    if (\Drupal::service('module_handler')->moduleExists('media_album_av_common')
      && \Drupal::hasService('media_album_av_common.album_media_access')) {
      return \Drupal::service('media_album_av_common.album_media_access')
        ->canViewMediaInAlbum($media, $node, $account);
    }
    // Published album node: nodeaccess/grants rules apply (standard API).
    // Unpublished containers stay exempt (see AlbumMediaAccessService).
    if ($node->isPublished() && !$node->access('view', $account)) {
      return FALSE;
    }
    return $media->access('view', $account) || $node->access('view', $account);
  }

  /**
   * Checks if the current user has access to a media based on row data.
   *
   * Reads the per-album access columns (allowed_roles, allowed_users,
   * in_album_gallery) when selected in the view, and falls back to the
   * parent entity's field item otherwise.
   *
   * @param object $row
   *   The view row containing media access data.
   *
   * @return bool
   *   TRUE if access is allowed, FALSE otherwise.
   */
  protected function hasMediaAccessFromRow($row): bool {
    $account = \Drupal::currentUser();
    $prefix = 'media_field_data_node__field_media_album_av_media_';

    // 1. Fast path: access columns selected directly in the view row.
    $access = [
      'roles' => $row->{$prefix . 'allowed_roles'} ?? NULL,
      'users' => $row->{$prefix . 'allowed_users'} ?? NULL,
      'gallery' => $row->{$prefix . 'in_album_gallery'} ?? NULL,
      'public' => $row->{$prefix . 'visu_public'} ?? NULL,
    ];

    $item = NULL;
    $mid = $row->{$prefix . 'mid'} ?? NULL;
    if ($mid && isset($row->_entity) && $row->_entity->hasField('field_media_album_av_media')) {
      foreach ($row->_entity->get('field_media_album_av_media') as $candidate) {
        if ((int) ($candidate->target_id ?? 0) === (int) $mid) {
          $item = $candidate;
          break;
        }
      }
    }

    $in_gallery = $access['gallery'];
    if (($in_gallery === NULL || $in_gallery === '') && $item && method_exists($item, 'isInAlbumGallery')) {
      $in_gallery = $item->isInAlbumGallery() ? 1 : 0;
    }
    if ($in_gallery !== NULL && $in_gallery !== '' && !(bool) $in_gallery) {
      return FALSE;
    }

    $visu_public = $access['public'];
    if ($visu_public === NULL && $item && method_exists($item, 'isVisuPublic')) {
      $visu_public = $item->isVisuPublic() ? 1 : 0;
    }
    if ($visu_public !== NULL && $visu_public !== '' && (bool) $visu_public) {
      return TRUE;
    }

    if ($access['roles'] !== NULL || $access['users'] !== NULL || $access['gallery'] !== NULL) {
      return $this->checkAccessValues($access['roles'], $access['users'], $account);
    }

    // 2. Fallback: read the field item from the parent entity.
    if ($item && method_exists($item, 'access')) {
      return $item->access($account);
    }

    // No restriction found: public by default.
    return TRUE;
  }


  /**
   * Checks decoded access values against an account.
   */
  protected function checkAccessValues($allowed_roles_json, $allowed_users_json, $account): bool {
    if (empty($allowed_roles_json) && empty($allowed_users_json)) {
      return TRUE;
    }

    if (!empty($allowed_users_json)) {
      $allowed_users = json_decode($allowed_users_json, TRUE);
      if (is_array($allowed_users) && in_array($account->id(), $allowed_users, TRUE)) {
        return TRUE;
      }
    }

    if (!empty($allowed_roles_json)) {
      $allowed_roles = json_decode($allowed_roles_json, TRUE);
      if (is_array($allowed_roles)) {
        $account_roles = $account->getRoles();
        foreach ($allowed_roles as $role) {
          if (in_array($role, $account_roles, TRUE)) {
            return TRUE;
          }
        }
      }
    }

    return FALSE;
  }

  /**
   * Trouve le nom du champ NID dans les handlers de la vue.
   *
   * @return string|null
   *   Le nom du champ ou NULL si non trouvé.
   */
  protected function getNidFieldName() {
    foreach ($this->displayHandler->getHandlers('field') as $field_name => $handler) {
      // Cherche nid dans field ou realField.
      if (isset($handler->field) && $handler->field === 'nid') {
        return $field_name;
      }
      if (isset($handler->realField) && $handler->realField === 'nid') {
        return $field_name;
      }
    }
    return NULL;
  }

  /**
   * Récupère la valeur d'un champ depuis une row.
   *
   * @param object $row
   *   The view row.
   * @param string $field_name
   *   The field name/key.
   *
   * @return mixed
   *   The field value.
   */
  protected function getFieldValueFromRow($row, $field_name) {
    // Si c'est une propriété directe (nid sur node)
    if (isset($row->$field_name)) {
      return $row->$field_name;
    }
    // Si c'est dans _entity.
    if (isset($row->_entity) && $row->_entity->hasField($field_name)) {
      return $row->_entity->get($field_name)->value;
    }
    // Si c'est dans le rendered output (plus complexe, nécessite le field handler)
    if (isset($this->view->field[$field_name])) {
      return $this->view->field[$field_name]->getValue($row);
    }
    return NULL;
  }

}
