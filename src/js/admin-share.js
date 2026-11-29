/**
 * Page for pictures shared from other apps (admin/geteiltes-bild?geteilt=<id>).
 *
 * The service worker (sw.js) kept the shared files in IndexedDB instead of
 * sending them to the server in one huge request. This page shows them and
 * offers the targets: "insert into a content" (files go to the server one
 * by one, then the known server-side flow continues) and one section per
 * module (manifest "share"), whose script gets the files through
 *
 *   window.PMS_SHARED = { files: File[], done: function () }
 *   document event "pms-shared-files" (detail: the same object)
 *
 * and calls done() once it has taken them, which removes them here.
 */
(function () {
    'use strict';

    var DB = 'pms-share';
    var STORE = 'files';

    function db() {
        return new Promise(function (resolve, reject) {
            var open = indexedDB.open(DB, 1);
            open.onupgradeneeded = function () {
                open.result.createObjectStore(STORE);
            };
            open.onsuccess = function () {
                resolve(open.result);
            };
            open.onerror = function () {
                reject(open.error);
            };
        });
    }

    function request(mode, run) {
        return db().then(function (database) {
            return new Promise(function (resolve, reject) {
                var tx = database.transaction(STORE, mode);
                var result = run(tx.objectStore(STORE));
                tx.oncomplete = function () {
                    resolve(result && 'result' in result ? result.result : undefined);
                };
                tx.onerror = function () {
                    reject(tx.error);
                };
            });
        });
    }

    function size(bytes) {
        return bytes > 1048576 ? (bytes / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.round(bytes / 1024) + ' KB';
    }

    /** JPEG of at most 3000 px for the content flow, original where the browser cannot decode it. */
    function forContent(file) {
        if (typeof createImageBitmap !== 'function' || file.size < 4 * 1048576 && /jpe?g|png|gif/i.test(file.type)) {
            return Promise.resolve(file);
        }
        return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bitmap) {
            var scale = Math.min(1, 3000 / Math.max(bitmap.width, bitmap.height));
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * scale);
            canvas.height = Math.round(bitmap.height * scale);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            return new Promise(function (resolve) {
                canvas.toBlob(function (blob) {
                    resolve(blob ? new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file);
                }, 'image/jpeg', 0.9);
            });
        }).catch(function () {
            return file;
        });
    }

    function start(root) {
        var id = root.getAttribute('data-share-id');
        var previews = root.querySelector('[data-share-previews]');
        var missing = root.querySelector('[data-share-missing]');
        var targets = document.querySelectorAll('[data-share-target]');

        function showMissing() {
            missing.hidden = false;
            targets.forEach(function (target) {
                target.hidden = true;
            });
        }

        if (!('indexedDB' in window)) {
            showMissing();
            return;
        }

        request('readonly', function (store) {
            return store.get(id);
        }).then(function (record) {
            if (!record || !record.files || record.files.length === 0) {
                showMissing();
                return;
            }
            var files = record.files;

            root.querySelector('[data-share-count]').textContent = files.length === 1 ? '1 Bild' : files.length + ' Bilder';
            files.forEach(function (file) {
                var figure = document.createElement('figure');
                var img = document.createElement('img');
                img.alt = '';
                img.src = URL.createObjectURL(file);
                img.onerror = function () {
                    figure.classList.add('share-preview-unreadable');
                };
                var caption = document.createElement('figcaption');
                caption.textContent = file.name + ' (' + size(file.size) + ')';
                figure.appendChild(img);
                figure.appendChild(caption);
                previews.appendChild(figure);
            });

            var shared = {
                files: files,
                done: function () {
                    return request('readwrite', function (store) {
                        store.delete(id);
                    });
                }
            };
            window.PMS_SHARED = shared;
            document.dispatchEvent(new CustomEvent('pms-shared-files', { detail: shared }));

            initContentTarget(root, shared);
            root.querySelector('[data-share-discard]').addEventListener('click', function () {
                shared.done().then(function () {
                    location.href = root.getAttribute('data-home');
                });
            });
        }).catch(showMissing);
    }

    /** "Insert into a content": upload one by one, then the server-side page. */
    function initContentTarget(root, shared) {
        var button = document.querySelector('[data-share-content]');
        if (!button) {
            return;
        }
        var status = document.querySelector('[data-share-content-status]');
        button.addEventListener('click', function () {
            button.disabled = true;
            var failed = 0;
            var chain = Promise.resolve();
            shared.files.forEach(function (file, index) {
                chain = chain.then(function () {
                    status.textContent = 'Bild ' + (index + 1) + ' von ' + shared.files.length + ' wird übertragen …';
                    return forContent(file);
                }).then(function (prepared) {
                    var data = new FormData();
                    data.append('images[]', prepared, prepared.name);
                    return fetch(button.getAttribute('data-url'), { method: 'POST', body: data, credentials: 'same-origin' });
                }).then(function (response) {
                    if (!response.ok) {
                        failed++;
                    }
                }, function () {
                    failed++;
                });
            });
            chain.then(function () {
                return shared.done();
            }).then(function () {
                // The server-side page lists what arrived (and any errors)
                location.href = button.getAttribute('data-next');
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-share-id]');
        if (root) {
            start(root);
        }
    });
})();
