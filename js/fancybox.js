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
   * Rewinds the active slide video and pauses videos from other slides.
   */
  function resetActiveVideo(instance) {
    if (!instance || typeof instance.getSlide !== "function") {
      return;
    }

    const activeVideos = getSlideVideos(instance.getSlide());
    activeVideos.forEach(rewindVideo);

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
    getSlideVideos(slide).forEach(rewindVideo);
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
      const preload = Math.max(
        0,
        Number.parseInt(albumSettings.preload, 10) || 0,
      );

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
          const fancyboxOptions = isFancyboxV6
            ? {
                // Version 6: plugins are attached to the Carousel.
                Carousel: {
                  Lazyload: {
                    preload: preload,
                  },
                  Thumbs: {
                    minCount: 1,
                    showOnStart: true,
                    type: "modern",
                  },
                },
                // Always restart videos from the beginning when their slide
                // becomes active, and stop videos from previous slides.
                on: {
                  "Carousel.change": (instance) => resetActiveVideo(instance),
                  "Carousel.contentReady": (instance, carousel, slide) => {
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
                preload: preload,
                Thumbs: {
                  minCount: 1,
                  showOnStart: true,
                  type: "modern",
                },
                on: {
                  "Carousel.change": (instance) => resetActiveVideo(instance),
                  done: (instance, slide) => resetSlideVideo(slide),
                },
              };

          window.Fancybox.show(items, fancyboxOptions);
        });
      });

      console.log("✓ Album gallery initialized (Fancybox)");
    },
  };
})(jQuery, Drupal, drupalSettings, window.once);
