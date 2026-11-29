/*
 * Gallery backend: upload with shrinking in the browser, QR code, print.
 *
 * Each picture is decoded here (upright by its EXIF orientation), scaled to
 * at most the pixel limit and encoded as WebP below the byte limit - the
 * same loop as Pms\Support\ImageShrink on the server, which encodes the
 * result once more. Pictures go up one by one, so twenty phone photos never
 * exceed the server's request limit, and one failure does not stop the rest.
 */
(function () {
    'use strict';

    var QUALITY_MAX = 0.85;
    var QUALITY_FLOOR = 0.55;

    function toBlob(canvas, quality) {
        return new Promise(function (resolve) {
            canvas.toBlob(resolve, 'image/webp', quality);
        });
    }

    /** WebP blob below maxBytes, or null where the browser cannot do it. */
    function shrink(file, maxBytes, maxPixels) {
        if (typeof createImageBitmap !== 'function') {
            return Promise.resolve(null);
        }
        return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bitmap) {
            var scale = Math.min(1, Math.sqrt(maxPixels / (bitmap.width * bitmap.height)));
            var canvas = document.createElement('canvas');

            function attempt() {
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                var context = canvas.getContext('2d');
                context.fillStyle = '#fff';
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

                return toBlob(canvas, QUALITY_MAX).then(function (blob) {
                    if (!blob || blob.type !== 'image/webp') {
                        return null; // no WebP encoder (older Safari): the server shrinks
                    }
                    if (blob.size <= maxBytes) {
                        return blob;
                    }
                    return toBlob(canvas, QUALITY_FLOOR).then(function (floor) {
                        if (floor.size > maxBytes) {
                            // Size grows with the pixel count: jump close to the fitting size
                            scale *= Math.min(0.85, Math.max(0.3, Math.sqrt(maxBytes / floor.size) * 0.97));
                            return attempt();
                        }
                        return search(QUALITY_FLOOR, QUALITY_MAX, floor, 5);
                    });
                });
            }

            function search(low, high, best, steps) {
                if (steps === 0) {
                    return Promise.resolve(best);
                }
                var middle = (low + high) / 2;
                return toBlob(canvas, middle).then(function (blob) {
                    return blob.size <= maxBytes
                        ? search(middle, high, blob, steps - 1)
                        : search(low, middle, best, steps - 1);
                });
            }

            return attempt().then(function (result) {
                if (bitmap.close) {
                    bitmap.close();
                }
                return result;
            });
        });
    }

    function initUpload(box) {
        var input = box.querySelector('input[type=file]');
        var drop = box.querySelector('.galerie-drop');
        var list = box.querySelector('.galerie-progress');
        var maxBytes = parseInt(box.getAttribute('data-max-bytes'), 10);
        var maxPixels = parseInt(box.getAttribute('data-max-pixels'), 10);
        var queue = [];
        var running = 0;
        var succeeded = 0;

        function row(file) {
            var li = document.createElement('li');
            li.textContent = file.name + ': wartet';
            list.appendChild(li);
            return li;
        }

        function upload(file, li) {
            li.textContent = file.name + ': wird verkleinert';
            return shrink(file, maxBytes, maxPixels).catch(function () {
                return null;
            }).then(function (blob) {
                if (!blob && /heic|heif/i.test(file.type + file.name)) {
                    throw new Error('HEIC-Bilder kann der Browser nicht lesen. Bitte als JPEG teilen.');
                }
                var data = new FormData();
                data.append('pms_token', box.getAttribute('data-token'));
                data.append('album', box.getAttribute('data-album'));
                data.append('bild', blob || file, blob ? file.name.replace(/\.[^.]+$/, '') + '.webp' : file.name);
                li.textContent = file.name + ': wird hochgeladen';
                return fetch(box.getAttribute('data-url'), { method: 'POST', body: data, credentials: 'same-origin' });
            }).then(function (response) {
                return response.json().catch(function () {
                    return { error: 'Antwort des Servers unlesbar (' + response.status + ')' };
                });
            }).then(function (result) {
                if (result.error) {
                    throw new Error(result.error);
                }
                succeeded++;
                li.className = 'ok';
                li.textContent = file.name + ': fertig (' + Math.round(result.bytes / 1024) + ' KB)';
            }).catch(function (error) {
                li.className = 'error';
                li.textContent = file.name + ': ' + (error.message || 'fehlgeschlagen');
            });
        }

        function next() {
            while (running < 2 && queue.length > 0) {
                var job = queue.shift();
                running++;
                upload(job.file, job.li).then(function () {
                    running--;
                    if (queue.length === 0 && running === 0) {
                        finished();
                    } else {
                        next();
                    }
                });
            }
        }

        function finished() {
            if (succeeded > 0) {
                var li = document.createElement('li');
                li.textContent = succeeded + ' Bild(er) gespeichert, die Seite wird neu geladen …';
                list.appendChild(li);
                setTimeout(function () {
                    location.reload();
                }, 1200);
            }
        }

        function add(files) {
            Array.prototype.forEach.call(files, function (file) {
                queue.push({ file: file, li: row(file) });
            });
            next();
        }

        input.addEventListener('change', function () {
            add(input.files);
            input.value = '';
        });
        ['dragenter', 'dragover'].forEach(function (name) {
            drop.addEventListener(name, function (event) {
                event.preventDefault();
                drop.classList.add('is-over');
            });
        });
        ['dragleave', 'drop'].forEach(function (name) {
            drop.addEventListener(name, function () {
                drop.classList.remove('is-over');
            });
        });
        drop.addEventListener('drop', function (event) {
            event.preventDefault();
            add(event.dataTransfer.files);
        });

        // Pictures handed over by the share target (see admin share page)
        box.galerieAdd = add;
        document.dispatchEvent(new CustomEvent('galerie-upload-ready', { detail: box }));
    }

    function initQr(el) {
        if (typeof window.qrcode !== 'function') {
            return;
        }
        var qr = window.qrcode(0, 'M');
        qr.addData(el.getAttribute('data-galerie-qr'));
        qr.make();
        el.innerHTML = qr.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
    }

    function start() {
        document.querySelectorAll('[data-galerie-upload]').forEach(initUpload);
        document.querySelectorAll('[data-galerie-qr]').forEach(initQr);
        document.querySelectorAll('[data-galerie-print]').forEach(function (button) {
            button.addEventListener('click', function () {
                window.print();
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
