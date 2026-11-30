(function ($, Drupal, drupalSettings, once) {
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
                // Version 6 handles HTML5 videos through the Video plugin.
                item.type =
                  isFancyboxV6 && mediaType === "video"
                    ? "html5video"
                    : mediaType;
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
              }
            : {
                // Version 4: preload and Thumbs are root options.
                preload: preload,
                Thumbs: {
                  minCount: 1,
                  showOnStart: true,
                  type: "modern",
                },
              };

          window.Fancybox.show(items, fancyboxOptions);
        });
      });

      console.log("✓ Album gallery initialized (Fancybox)");
    },
  };
})(jQuery, Drupal, drupalSettings, window.once);
