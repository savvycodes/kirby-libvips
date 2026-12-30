(function () {
  const maxBytes = 10 * 1024 * 1024;

  function validateImage(file) {
    const imageExtension = /\.(avif|bmp|gif|heic|heif|jpe?g|png|svg|tiff?|webp)$/i;
    if (!file.type.startsWith("image/") && !imageExtension.test(file.name)) return;
    if (file.size > maxBytes) {
      throw new Error(window.panel.$t("savvycodes.libvips.upload.tooLarge"));
    }
  }

  panel.plugin("savvycodes/kirby-libvips", {
    use: [function (app) {
      for (const name of ["k-upload-dialog", "k-upload-replace-dialog"]) {
        const original = app.component(name);
        if (typeof original.extend === "function") {
          // Kirby 4 and 5 use Vue 2, which exposes the render helper as an argument.
          app.component(name, original.extend({
            render(h) {
              const dialog = original.options.render.call(this, h);
              const content = dialog.componentOptions || dialog;
              content.children = [
                h("p", { class: "k-libvips-upload-notice", attrs: { role: "note" } },
                  this.$t("savvycodes.libvips.upload.notice")),
                ...(content.children || [])
              ];
              return dialog;
            }
          }));
        } else {
          // Kirby 6 uses Vue 3. Wrap the inner dialog to extend its default slot.
          app.component(name, {
            ...original,
            components: {
              ...original.components,
              "k-dialog": {
                components: { NativeDialog: app.component("k-dialog") },
                template: `
                  <native-dialog>
                    <p class="k-libvips-upload-notice" role="note">{{ $t("savvycodes.libvips.upload.notice") }}</p>
                    <slot />
                  </native-dialog>
                `
              }
            }
          });
        }
      }
    }],
    created: function (app) {
      const uploader = app.$panel.upload;
      const createFile = uploader.file;
      uploader.file = function (source) {
        const file = createFile.call(this, source);
        try {
          validateImage(source);
        } catch (error) {
          file.error = error.message;
        }
        return file;
      };
      const upload = uploader.upload;
      uploader.upload = async function (file, attributes) {
        try {
          validateImage(file.src);
        } catch (error) {
          file.error = error.message;
          file.progress = 0;
          return;
        }
        return upload.call(this, file, attributes);
      };
    }
  });
})();
