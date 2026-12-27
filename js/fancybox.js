(function ($, Drupal, drupalSettings, once) {
  /**
   * Returns the <video> elements belonging to a Fancybox slide.
   */
  function getSlideVideos(slide) {
    if (!slide) {
      return [];
    }

    const videos = [];
    const slideElement = slide.el || slide.$el || slide.$content;

    if (slideElement) {
      if (slideElement.tagName === "VIDEO") {
        videos.push(slideElement);
      } else if (slideElement.querySelectorAll) {
        videos.push(...slideElement.querySelectorAll("video"));
      }
    }

    // Fancybox 4 may render videos inside an iframe. Reset those too when
    // the iframe is same-origin (otherwise it cannot be controlled).
    if (slideElement && slideElement.querySelectorAll) {
      slideElement.querySelectorAll("iframe").forEach((iframe) => {
        try {
          const doc = iframe.contentDocument;
          const video = doc && doc.querySelector("video");
          if (video) {
            videos.push(video);
          }
        } catch (error) {
          // Cross-origin iframe: nothing we can do.
        }
      });
    }

    return videos;
  }

  /**
   * Rewinds a video to its beginning.
   */
  function rewindVideo(video) {
    if (!video || video.tagName !== "VIDEO") {
      return;
    }

    const rewind = () => {
      try {
        if (video.currentTime !== 0) {
          video.currentTime = 0;
        }
      } catch (error) {
        // The metadata might not be available yet.
      }
    };

    // currentTime can only be set once the metadata has been loaded.
    if (video.readyState >= 1) {
      rewind();
    } else {
      video.addEventListener("loadedmetadata", rewind, { once: true });
    }
  }

  /**
   * Streaming progressif : limite le buffer avant pour éviter le
   * téléchargement complet d'un coup. Le navigateur ne garde qu'une
   * fenêtre d'avance (~30s) et libère le reste : 1er chargement = début
   * + fenêtre, lectures suivantes = petits segments au fil de la lecture.
   */
  function enableProgressiveStreaming(video) {
    if (!video || video.dataset.albumStreamBound === "1") {
      return;
    }
    video.dataset.albumStreamBound = "1";
    const AHEAD_SECONDS = 30;

    function trimBuffer() {
      try {
        const buffered = video.buffered;
        const current = video.currentTime || 0;
        if (!buffered || buffered.length === 0) {
          return;
        }
        // Supprime tout ce qui dépasse la fenêtre d'avance.
        for (let i = 0; i < buffered.length; i++) {
          const end = buffered.end(i);
          if (end > current + AHEAD_SECONDS) {
            const removeEnd = end;
            const removeStart = Math.max(current + AHEAD_SECONDS, buffered.start(i));
            if (removeEnd > removeStart && video.seekable.length) {
              // MediaSource non utilisé ici : on ne peut pas retirer du
              // buffer progressif natif, mais on peut stopper la frénésie
              // du navigateur en repassant preload à metadata une fois
              // la fenêtre couverte.
              break;
            }
          }
        }
        // Fenêtre couverte : fige le préchargement pour stopper le
        // téléchargement continu, la lecture reprend à la demande.
        const lastEnd = buffered.end(buffered.length - 1);
        if (lastEnd > current + AHEAD_SECONDS && video.preload !== "none") {
          video.preload = "none";
        } else if (lastEnd <= current + 5 && video.preload === "none") {
          video.preload = "metadata";
        }
      } catch (error) {
        // Buffer non disponible (métadonnées non chargées).
      }
    }

    video.addEventListener("progress", trimBuffer);
    video.addEventListener("timeupdate", trimBuffer);
    video.addEventListener("seeking", function () {
      // Après un seek, on rouvre le préchargement pour remplir la
      // nouvelle fenêtre, puis trimBuffer la refermera.
      if (video.preload === "none") {
        video.preload = "metadata";
      }
    });
  }

  /**
   * Rewinds the active slide video and pauses videos from other slides.
   */
  function resetActiveVideo(instance) {
    if (!instance || typeof instance.getSlide !== "function") {
      return;
    }

    const activeVideos = getSlideVideos(instance.getSlide());
    activeVideos.forEach(function (video) {
      enableProgressiveStreaming(video);
      rewindVideo(video);
    });

    // Retrieve all slides so we never pause the video of the active slide,
    // even when its content has not been rendered yet.
    const carousel =
      (typeof instance.getCarousel === "function" && instance.getCarousel()) ||
      instance.Carousel ||
      instance;
    const slides =
      carousel && typeof carousel.getSlides === "function"
        ? carousel.getSlides()
        : [];

    const active = new Set(activeVideos);
    slides.forEach((slide) => {
      getSlideVideos(slide).forEach((video) => {
        if (!active.has(video)) {
          try {
            video.pause();
          } catch (error) {
            // Ignore.
          }
        }
      });
    });
  }

  /**
   * Rewinds all videos contained in a given slide.
   */
  function resetSlideVideo(slide) {
    getSlideVideos(slide).forEach(function (video) {
      enableProgressiveStreaming(video);
      rewindVideo(video);
    });
  }

  /**
   * Adds a ▶ badge on the thumbnail-strip (Thumbs) entries of video slides.
   *
   * The thumbnail images themselves are never modified: the badge is a
   * purely DOM/CSS overlay appended to the generated thumb element,
   * matched to its slide by index (v6: .f-thumbs__slide[index],
   * v4: .fancybox__thumb[data-index]).
   */
  function markVideoThumbs(instance) {
    try {
      const carousel =
        (typeof instance.getCarousel === "function" && instance.getCarousel()) ||
        instance.Carousel ||
        instance;
      const slides =
        carousel && typeof carousel.getSlides === "function"
          ? carousel.getSlides()
          : [];
      const containerEl =
        (instance.$container && instance.$container[0]) ||
        instance.container ||
        document;
      // Fancybox 6: .f-thumbs carousel whose slides are
      // .f-thumbs__slide[index] wrapping a <button class="f-html|f-image">.
      // Fancybox 4: .fancybox__thumbs strip of .fancybox__thumb[data-index].
      const thumbsWrap =
        containerEl.querySelector(".f-thumbs") ||
        containerEl.querySelector(".fancybox__thumbs") ||
        containerEl;
      const v6Slides = thumbsWrap.querySelectorAll(".f-thumbs__slide");
      const v4Thumbs = thumbsWrap.querySelectorAll(".fancybox__thumb");

      function slideIsVideo(index, thumb) {
        const slide = slides[index];
        const type = slide && slide.type ? String(slide.type) : "";
        if (type === "html5video" || type === "video") {
          return true;
        }
        if (!thumb) {
          return false;
        }
        // DOM signals, by version:
        // - v6: our item.thumbClass marker copied onto the thumb slide.
        // - v4: the thumb slide itself carries has-html5video (copied
        //   from the main slide type), and thumbClass may land on the
        //   inner .fancybox__thumb div instead of the slide wrapper.
        // NB: do NOT use the v6 button's f-html class as a signal: the
        // Carousel adds it to every thumb button, photos included.
        return !!(
          thumb.classList.contains("fancybox-thumb--video") ||
          thumb.classList.contains("has-html5video") ||
          thumb.querySelector(".fancybox-thumb--video, .has-html5video")
        );
      }

      function findThumb(index) {
        return (
          thumbsWrap.querySelector('.f-thumbs__slide[index="' + index + '"]') ||
          thumbsWrap.querySelector('[data-index="' + index + '"]') ||
          v6Slides[index] ||
          v4Thumbs[index] ||
          null
        );
      }

      const count = Math.max(slides.length, v6Slides.length, v4Thumbs.length);
      for (let index = 0; index < count; index++) {
        const thumb = findThumb(index);
        if (!slideIsVideo(index, thumb)) {
          continue;
        }
        if (!thumb || thumb.querySelector(".fancybox-video-badge")) {
          continue;
        }
        const badge = document.createElement("span");
        badge.className = "fancybox-video-badge";
        badge.setAttribute("aria-hidden", "true");
        badge.textContent = "▶";
        thumb.appendChild(badge);
      }
    } catch (error) {
      // Best effort: the thumbs strip simply stays unmarked.
    }
  }

  /**
   * Video.js 10 markup for a local video.
   *
   * Fancybox replaces {{src}} and {{poster}}. The large centre play button
   * is deliberately not part of this custom interface: the controls stay in
   * the compact bottom bar.
   */
  const VIDEO_PLAYER_TEMPLATE = `
    <video-player>
      <media-container class="album-vjs-player">
        <video src="{{src}}" playsinline preload="{{videopreload}}" poster="{{poster}}" data-album-stream="1">
          <a href="{{src}}">Vidéo non disponible</a>
        </video>
        <media-controls>
          <media-controls-content class="album-vjs-controls">
            <media-time-slider class="album-vjs-time-slider">
              <media-slider-track class="album-vjs-track">
                <media-slider-buffer class="album-vjs-buffer"></media-slider-buffer>
                <media-slider-fill class="album-vjs-fill"></media-slider-fill>
              </media-slider-track>
              <media-slider-thumb class="album-vjs-thumb"></media-slider-thumb>
            </media-time-slider>
            <media-controls-group class="album-vjs-controls-group">
              <media-play-button class="album-vjs-button album-vjs-play">
                <svg class="album-vjs-icon album-vjs-icon-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
                <svg class="album-vjs-icon album-vjs-icon-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 5h4v14H6zM14 5h4v14h-4z"/></svg>
              </media-play-button>
              <media-time type="current" class="album-vjs-time"></media-time>
              <media-time type="duration" class="album-vjs-time"></media-time>
              <media-mute-button class="album-vjs-button album-vjs-mute">
                <svg class="album-vjs-icon album-vjs-icon-volume" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4zm12.5 3a4.5 4.5 0 0 0-2.5-4v8a4.5 4.5 0 0 0 2.5-4z"/></svg>
                <svg class="album-vjs-icon album-vjs-icon-muted" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9v6h4l5 4V5L8 9H4zm12.6 3 2.4 2.4-1.4 1.4-2.4-2.4-2.4 2.4-1.4-1.4 2.4-2.4-2.4-2.4 1.4-1.4 2.4 2.4 2.4-2.4 1.4 1.4z"/></svg>
              </media-mute-button>
              <media-fullscreen-button class="album-vjs-button album-vjs-fullscreen">
                <svg class="album-vjs-icon album-vjs-icon-fullscreen" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h6v2H6v4H4V4zm10 0h6v6h-2V6h-4V4zM4 14h2v4h4v2H4v-6zm14 0h2v6h-6v-2h4v-4z"/></svg>
                <svg class="album-vjs-icon album-vjs-icon-exit-fullscreen" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4h2v6H4V8h4V4zm6 0h2v4h4v2h-6V4zM4 14h6v6H8v-4H4v-2zm10 0h6v2h-4v4h-2v-6z"/></svg>
              </media-fullscreen-button>
            </media-controls-group>
          </media-controls-content>
        </media-controls>
        <media-gesture type="tap" action="togglePaused"></media-gesture>
        <media-hotkey keys="Space" action="togglePaused"></media-hotkey>
        <media-hotkey keys="m" action="toggleMuted"></media-hotkey>
        <media-hotkey keys="f" action="toggleFullscreen"></media-hotkey>
        <media-hotkey keys="ArrowLeft" action="seekStep" value="-5"></media-hotkey>
        <media-hotkey keys="ArrowRight" action="seekStep" value="5"></media-hotkey>
        <media-status-announcer></media-status-announcer>
        <media-error-dialog>
          <media-dialog-popup class="album-vjs-error">
            <media-dialog-title></media-dialog-title>
            <media-dialog-description></media-dialog-description>
            <media-dialog-close>Fermer</media-dialog-close>
          </media-dialog-popup>
        </media-error-dialog>
      </media-container>
    </video-player>`;

  /**
   * Returns the Video.js markup used by Fancybox for local videos.
   */
  function getVideoPlayerTemplate(videoPreload) {
    const mode = ["metadata", "auto", "none"].includes(videoPreload)
      ? videoPreload
      : "metadata";
    return VIDEO_PLAYER_TEMPLATE.split("{{videopreload}}").join(mode);
  }

  Drupal.behaviors.fancyboxAlbums = {
    attach: function (context, settings) {
      console.log("=== Album Gallery (Flexbox + Fancybox) ===");

      if (!drupalSettings.settings?.albumFancybox) {
        console.log(
          "Album Fancybox settings not found, skipping initialization.",
        );
        return;
      }

      const albumSettings = drupalSettings.settings.albumFancybox || {};
      const fancyboxVersion = String(albumSettings.version || "4");
      const isFancyboxV6 = fancyboxVersion === "6";
      // Préchargement séparé images / vidéos : les images sont légères
      // (preload), les vidéos ne chargent que leurs métadonnées
      // (video_preload_count + video_preload), jamais le flux complet.
      const preload = Math.max(
        0,
        Number.parseInt(albumSettings.preload, 10) || 0,
      );
      const videoPreloadCount = Math.max(
        0,
        Number.parseInt(albumSettings.video_preload_count, 10) || 0,
      );
      const videoPreload = albumSettings.video_preload || "metadata";

      const itemSelector = ".flexbox-item.album-item";

      // Ajustement dimensions thumbnails (inchangé)
      $(once("fb-flexbox-adjust", itemSelector, context)).each(function () {
        const $item = $(this);
        $item.attr("width", albumSettings.thumbnail_width || "200");
        $item.attr("height", albumSettings.thumbnail_height || "200");
      });

      // Initialisation Fancybox
      $(once("fb-init", ".album-cover", context)).each(function () {
        $(this).on("click", function (e) {
          e.preventDefault();

          const albumId = $(this).data("album-id");
          const $album = $("#" + albumId);

          if (!$album.length) {
            console.warn("Album container not found:", albumId);
            return;
          }

          if (!window.Fancybox || typeof window.Fancybox.show !== "function") {
            console.error("Fancybox is not loaded!");
            return;
          }

          // Associer les items à une galerie Fancybox
          const $links = $album.find("a.fancybox__item");

          if (!$links.length) {
            console.warn("No items found in album:", albumId);
            return;
          }

          // Ajouter attribut Fancybox si absent
          $links.each(function () {
            if (!$(this).attr("data-fancybox")) {
              $(this).attr("data-fancybox", albumId);
            }
          });

          // Build explicit items to avoid undefined src resolution.
          const items = $links
            .map(function () {
              const $link = $(this);
              const src = $link.attr("href") || $link.data("src");

              // Skip malformed entries; they trigger /undefined requests.
              if (!src || src === "undefined") {
                return null;
              }

              const item = {
                src: src,
                caption: $link.attr("data-caption") || "",
              };

              const thumb = $link.attr("data-thumb");
              if (thumb) {
                // Fancybox 4 uses `thumb`, version 6 uses `thumbSrc`.
                if (isFancyboxV6) {
                  item.thumbSrc = thumb;
                } else {
                  item.thumb = thumb;
                }
              }

              const mediaType = $link.attr("data-type");
              if (mediaType) {
                // Local video files must use the HTML5 video type in both
                // versions. "video" is reserved for embedded providers
                // (YouTube/Vimeo), which would render the file in an iframe.
                if (mediaType === "video") {
                  item.type = "html5video";
                  // Copied by Fancybox onto the generated thumb element
                  // (.f-thumbs__slide in v6): a reliable video marker
                  // for markVideoThumbs(), whatever slide.type becomes.
                  item.thumbClass = "fancybox-thumb--video";

                  // Fancybox 4 does not infer the source format when the
                  // type is provided explicitly, so provide it ourselves.
                  const formatMatch = src.match(
                    /\.(mp4|mov|ogv|webm)(?:\?|#|$)/i,
                  );
                  if (formatMatch) {
                    const format =
                      "video/" +
                      (formatMatch[1].toLowerCase() === "ogv"
                        ? "ogg"
                        : formatMatch[1].toLowerCase());
                    item.format = format;
                    item.html5videoFormat = format;
                  }
                } else {
                  item.type = mediaType;
                }
              }

              return item;
            })
            .get()
            .filter(Boolean);

          if (!items.length) {
            console.warn("No valid Fancybox items found in album:", albumId);
            return;
          }

          // Ouvrir Fancybox sur le premier élément.
          // Preload séparé : images = preload (voisins), vidéos =
          // videoPreloadCount (métadonnées uniquement via le template).
          // Fancybox ne distingue pas les types pour le preload : on prend
          // le max pour ne pas casser la navigation, les vidéos restant
          // légères grâce au mode metadata.
          const carouselPreload = Math.max(preload, videoPreloadCount);
          const fancyboxOptions = isFancyboxV6
            ? {
                // Version 6: plugins are attached to the Carousel.
                Carousel: {
                  Lazyload: {
                    preload: carouselPreload,
                  },
                  Thumbs: {
                    minCount: 1,
                    showOnStart: true,
                    type: "modern",
                  },
                  Video: {
                    html5videoTpl: getVideoPlayerTemplate(videoPreload),
                  },
                },
                // Always restart videos from the beginning when their slide
                // becomes active, and stop videos from previous slides.
                on: {
                  ready: (instance) => markVideoThumbs(instance),
                  "Carousel.change": (instance) => {
                    resetActiveVideo(instance);
                    markVideoThumbs(instance);
                  },
                  "Carousel.contentReady": (instance, carousel, slide) => {
                    markVideoThumbs(instance);
                    if (
                      typeof instance.isCurrentSlide !== "function" ||
                      instance.isCurrentSlide(slide)
                    ) {
                      resetSlideVideo(slide);
                    }
                  },
                },
              }
            : {
                // Version 4: preload and Thumbs are root options.
                preload: carouselPreload,
                Thumbs: {
                  minCount: 1,
                  showOnStart: true,
                  type: "modern",
                },
                Html: {
                  html5video: {
                    tpl: getVideoPlayerTemplate(videoPreload),
                  },
                },
                on: {
                  ready: (instance) => markVideoThumbs(instance),
                  "Carousel.change": (instance) => {
                    resetActiveVideo(instance);
                    markVideoThumbs(instance);
                  },
                  done: (instance, slide) => {
                    markVideoThumbs(instance);
                    resetSlideVideo(slide);
                  },
                },
              };

          window.Fancybox.show(items, fancyboxOptions);
        });
      });

      console.log("✓ Album gallery initialized (Fancybox)");
    },
  };
})(jQuery, Drupal, drupalSettings, window.once);
