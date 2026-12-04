import { h } from "vue";

(function () {
  const maxBytes = 10 * 1024 * 1024;

  function validateImage(file) {
    const imageExtension = /\.(avif|bmp|gif|heic|heif|jpe?g|png|svg|tiff?|webp)$/i;
    if (!file.type.startsWith("image/") && !imageExtension.test(file.name)) return;
    if (file.size > maxBytes) {
      throw new Error(window.panel.t("savvycodes.libvips.upload.tooLarge"));
    }
  }

  panel.plugin("savvycodes/kirby-libvips", {
    use: [function (app) {
      for (const name of ["k-upload-dialog", "k-upload-replace-dialog"]) {
        const original = app.component(name);
        app.component(name, {
          ...original,
          render(...args) {
            const dialog = original.render.apply(this, args);
            const slots = dialog.children;
            return h(dialog.type, dialog.props, {
              ...slots,
              default: () => [
                h("p", { class: "k-libvips-upload-notice", role: "note" },
                  this.$t("savvycodes.libvips.upload.notice")),
                ...slots.default(),
              ],
            });
          }
        });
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
