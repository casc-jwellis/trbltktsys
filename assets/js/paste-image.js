/**
 * Lets people paste an image (a screenshot, or a copied picture) into a form
 * instead of saving it to a file first. Opt in per file input with
 * data-paste-image; pasting anywhere in that input's form (the text boxes
 * included) attaches the image to it, exactly as if it had been chosen with
 * the file picker, and shows a small removable preview under the input.
 *
 *   data-max-bytes  largest pasted image allowed (the server enforces it too)
 *   data-max-files  most files the input may hold (only meaningful with "multiple")
 *
 * Text pastes are never touched: if the clipboard carries any text (copying a
 * spreadsheet cell puts text and a picture on it), the browser pastes the text.
 */
(function () {
    var EXTENSIONS = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp' };
    var pasted = new WeakMap(); // file input -> [{file, url}] for the images pasted into it

    function sameFile(a, b) {
        return a.name === b.name && a.size === b.size && a.lastModified === b.lastModified;
    }

    function stamp() {
        var d = new Date();
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()) + '-' + pad(d.getHours()) + pad(d.getMinutes()) + pad(d.getSeconds());
    }

    function accepts(input, type) {
        var accept = input.getAttribute('accept');
        if (!accept) {
            return true;
        }
        return accept.split(',').some(function (t) { return t.trim().toLowerCase() === type; });
    }

    function panel(input) {
        var el = input.parentNode.querySelector('[data-paste-preview]');
        if (!el) {
            el = document.createElement('div');
            el.setAttribute('data-paste-preview', '');
            el.setAttribute('aria-live', 'polite');
            el.className = 'mt-2';
            input.insertAdjacentElement('afterend', el);
        }
        return el;
    }

    function setFiles(input, files) {
        var dt = new DataTransfer();
        files.forEach(function (f) { dt.items.add(f); });
        input.files = dt.files;
    }

    function render(input, message) {
        var items = pasted.get(input) || [];
        var el = panel(input);
        el.textContent = '';

        if (message) {
            var warn = document.createElement('div');
            warn.className = 'small text-danger mb-2';
            warn.textContent = message;
            el.appendChild(warn);
        }

        if (items.length) {
            var row = document.createElement('div');
            // The remove buttons stick out above each thumbnail, so the row needs room above them.
            row.className = 'd-flex flex-wrap gap-2 pt-2';
            items.forEach(function (item) {
                var box = document.createElement('div');
                box.className = 'position-relative border rounded p-1';

                var img = document.createElement('img');
                img.src = item.url;
                img.alt = 'Pasted image ' + item.file.name;
                img.style.cssText = 'display:block;max-height:80px;max-width:160px;';

                var remove = document.createElement('button');
                remove.type = 'button';
                // A red circle with a white cross reads on light and dark themes alike (Bootstrap's own close icon turns white in dark mode).
                remove.className = 'position-absolute top-0 end-0 border-0 rounded-circle bg-danger text-white d-flex align-items-center justify-content-center p-0';
                remove.style.cssText = 'width:22px;height:22px;font-size:16px;line-height:1;transform:translate(40%,-40%);';
                remove.textContent = '×';
                remove.setAttribute('aria-label', 'Remove ' + item.file.name);
                remove.title = 'Remove';
                remove.addEventListener('click', function () {
                    URL.revokeObjectURL(item.url);
                    pasted.set(input, (pasted.get(input) || []).filter(function (x) { return x !== item; }));
                    setFiles(input, Array.prototype.filter.call(input.files, function (f) { return !sameFile(f, item.file); }));
                    render(input);
                });

                box.appendChild(img);
                box.appendChild(remove);
                row.appendChild(box);
            });
            el.appendChild(row);
        }
    }

    // Anything chosen with the file picker replaces the selection, so drop previews of images no longer in it.
    function resync(input) {
        var current = Array.prototype.slice.call(input.files);
        var items = (pasted.get(input) || []).filter(function (item) {
            var kept = current.some(function (f) { return sameFile(f, item.file); });
            if (!kept) {
                URL.revokeObjectURL(item.url);
            }
            return kept;
        });
        pasted.set(input, items);
        render(input);
    }

    function clipboardImages(event) {
        var data = event.clipboardData;
        if (!data || !data.files || !data.files.length) {
            return [];
        }
        if (data.types && Array.prototype.indexOf.call(data.types, 'text/plain') !== -1 && data.getData('text/plain') !== '') {
            return [];
        }
        return Array.prototype.filter.call(data.files, function (f) { return EXTENSIONS[f.type]; });
    }

    document.addEventListener('paste', function (event) {
        var target = event.target;
        var form = target && target.closest ? target.closest('form') : null;
        var input = form ? form.querySelector('input[type="file"][data-paste-image]') : null;
        if (!input || typeof DataTransfer === 'undefined') {
            return;
        }

        var images = clipboardImages(event).filter(function (f) { return accepts(input, f.type); });
        if (!images.length) {
            return;
        }
        event.preventDefault();

        var maxBytes = parseInt(input.getAttribute('data-max-bytes'), 10) || 0;
        var maxFiles = input.multiple ? (parseInt(input.getAttribute('data-max-files'), 10) || 0) : 1;
        var existing = input.multiple ? Array.prototype.slice.call(input.files) : [];
        var previous = pasted.get(input) || [];
        var items = input.multiple ? previous : [];
        var message = '';

        if (!input.multiple) {
            images = images.slice(0, 1);
        }

        images.forEach(function (original, i) {
            if (maxBytes && original.size > maxBytes) {
                message = 'That image is too large (' + Math.round(maxBytes / 1024 / 1024) + ' MB max), so it was not attached.';
                return;
            }
            if (maxFiles && input.multiple && existing.length >= maxFiles) {
                message = 'Only ' + maxFiles + ' files can be attached, so the extra image was not added.';
                return;
            }
            var name = 'pasted-image-' + stamp() + (existing.length + i ? '-' + (existing.length + i + 1) : '') + '.' + EXTENSIONS[original.type];
            var file = new File([original], name, { type: original.type, lastModified: Date.now() });
            existing.push(file);
            items = items.concat([{ file: file, url: URL.createObjectURL(file) }]);
        });

        if (!input.multiple) {
            if (items.length) {
                // The new image replaces whatever was selected before, pasted or picked.
                previous.forEach(function (item) { URL.revokeObjectURL(item.url); });
                setFiles(input, existing);
                pasted.set(input, items);
            }
        } else {
            setFiles(input, existing);
            pasted.set(input, items);
        }
        render(input, message);
    });

    document.addEventListener('change', function (event) {
        var input = event.target;
        if (input instanceof HTMLInputElement && input.type === 'file' && input.hasAttribute('data-paste-image')) {
            resync(input);
        }
    });
})();
