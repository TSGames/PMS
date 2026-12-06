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

    /**
     * WebP blob below maxBytes, or null where the browser cannot do it.
     *
     * Encoding a 3-megapixel canvas costs a phone half a second, so the
     * size is estimated first: a small probe at the quality floor tells
     * how many bytes a pixel costs, which gives the edge length that fits.
     * Then usually two or three encodes at that size settle the quality.
     */
    function shrink(file, maxBytes, maxPixels) {
        if (typeof createImageBitmap !== 'function') {
            return Promise.resolve(null);
        }
        return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bitmap) {
            var pixels = bitmap.width * bitmap.height;
            var scale = Math.min(1, Math.sqrt(maxPixels / pixels));
            var canvas = document.createElement('canvas');

            function draw(target, factor) {
                target.width = Math.max(1, Math.round(bitmap.width * factor));
                target.height = Math.max(1, Math.round(bitmap.height * factor));
                var context = target.getContext('2d');
                context.fillStyle = '#fff';
                context.fillRect(0, 0, target.width, target.height);
                context.drawImage(bitmap, 0, 0, target.width, target.height);
            }

            function attempt() {
                draw(canvas, scale);
                return toBlob(canvas, QUALITY_MAX).then(function (blob) {
                    if (!blob || blob.type !== 'image/webp') {
                        return null; // no WebP encoder (older Safari): the server shrinks
                    }
                    if (blob.size <= maxBytes) {
                        return blob;
                    }
                    return toBlob(canvas, QUALITY_FLOOR).then(function (floor) {
                        if (floor.size > maxBytes) {
                            scale *= Math.min(0.9, Math.max(0.3, Math.sqrt(maxBytes / floor.size) * 0.97));
                            return attempt();
                        }
                        return search(QUALITY_FLOOR, QUALITY_MAX, floor, 3);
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

            // Probe: about a sixth of the target size, at the quality floor
            var probe = document.createElement('canvas');
            draw(probe, scale * 0.4);
            return toBlob(probe, QUALITY_FLOOR).then(function (sample) {
                if (sample && sample.type === 'image/webp') {
                    var perPixel = sample.size / (probe.width * probe.height);
                    scale = Math.min(scale, Math.sqrt(maxBytes * 0.9 / (perPixel * pixels)));
                }
                return attempt();
            }).then(function (result) {
                if (bitmap.close) {
                    bitmap.close();
                }
                return result;
            });
        });
    }

    /** Faces on a picture (blob), or -1 if the detector is not available. */
    function facesInBlob(box, blob) {
        return loadDetector(box).then(function () {
            return createImageBitmap(blob);
        }).then(function (bitmap) {
            var canvas = document.createElement('canvas');
            canvas.width = bitmap.width;
            canvas.height = bitmap.height;
            canvas.getContext('2d').drawImage(bitmap, 0, 0);
            if (bitmap.close) {
                bitmap.close();
            }
            return window.faceapi.detectAllFaces(canvas, new window.faceapi.SsdMobilenetv1Options({ minConfidence: 0.4, maxResults: 100 }));
        }).then(function (faces) {
            return faces.length;
        }, function () {
            return -1; // counted later with "Jetzt bewerten"
        });
    }

    /** The checkbox "count faces while uploading"; remembered on this device. */
    function detectChoice(box) {
        var checkbox = box.querySelector('[data-detect]');
        if (!checkbox) {
            return function () {
                return false;
            };
        }
        try {
            if (localStorage.getItem('pms-galerie-detect') === '0') {
                checkbox.checked = false;
            }
        } catch (e) {
            // No storage (private mode): the default stays
        }
        checkbox.addEventListener('change', function () {
            try {
                localStorage.setItem('pms-galerie-detect', checkbox.checked ? '1' : '0');
            } catch (e) {
                // ignore
            }
        });
        return function () {
            return checkbox.checked;
        };
    }

    /**
     * Uploads files one by one (two at a time) into an album and lists the
     * progress. options: url, token, maxBytes, maxPixels, list (an <ol>),
     * album() -> Promise of the album id, finished(succeeded).
     */
    function uploader(options) {
        var queue = [];
        var running = 0;
        var succeeded = 0;
        var albumId = null;

        function row(file) {
            var li = document.createElement('li');
            li.textContent = file.name + ': wartet';
            options.list.appendChild(li);
            return li;
        }

        function upload(file, li) {
            li.textContent = file.name + ': wird verkleinert';
            // 92 %: the server encodes once more and needs a little room,
            // otherwise it has to search the quality again
            return shrink(file, Math.floor(options.maxBytes * 0.92), options.maxPixels).catch(function () {
                return null;
            }).then(function (blob) {
                if (!blob && /heic|heif/i.test(file.type + file.name)) {
                    throw new Error('HEIC-Bilder kann der Browser nicht lesen. Bitte als JPEG teilen.');
                }
                if (!blob || !options.detect()) {
                    return [blob, -1];
                }
                li.textContent = file.name + ': Personen werden erkannt';
                return facesInBlob(options.box, blob).then(function (faces) {
                    return [blob, faces];
                });
            }).then(function (prepared) {
                var blob = prepared[0];
                var data = new FormData();
                data.append('pms_token', options.token);
                data.append('album', String(albumId));
                data.append('bild', blob || file, blob ? file.name.replace(/\.[^.]+$/, '') + '.webp' : file.name);
                if (prepared[1] >= 0) {
                    data.append('faces', String(prepared[1]));
                }
                li.textContent = file.name + ': wird hochgeladen';
                return fetch(options.url, { method: 'POST', body: data, credentials: 'same-origin' });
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
                        options.finished(succeeded);
                    } else {
                        next();
                    }
                });
            }
        }

        return function add(files) {
            var jobs = Array.prototype.map.call(files, function (file) {
                return { file: file, li: row(file) };
            });
            return options.album().then(function (id) {
                albumId = id;
                queue = queue.concat(jobs);
                next();
            }, function (error) {
                jobs.forEach(function (job) {
                    job.li.className = 'error';
                    job.li.textContent = job.file.name + ': ' + error.message;
                });
                throw error;
            });
        };
    }

    function settings(box) {
        return {
            box: box,
            detect: detectChoice(box),
            url: box.getAttribute('data-url'),
            token: box.getAttribute('data-token'),
            maxBytes: parseInt(box.getAttribute('data-max-bytes'), 10),
            maxPixels: parseInt(box.getAttribute('data-max-pixels'), 10),
            list: box.querySelector('.galerie-progress')
        };
    }

    function initUpload(box) {
        var input = box.querySelector('input[type=file]');
        var drop = box.querySelector('.galerie-drop');
        var options = settings(box);
        options.album = function () {
            return Promise.resolve(box.getAttribute('data-album'));
        };
        options.finished = function (succeeded) {
            if (succeeded > 0) {
                var li = document.createElement('li');
                li.textContent = succeeded + ' Bild(er) gespeichert, die Seite wird neu geladen …';
                options.list.appendChild(li);
                setTimeout(function () {
                    location.reload();
                }, 1200);
            }
        };
        var add = uploader(options);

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
    }

    /** Target on the share page: album chosen or created, then upload. */
    function initShare(box) {
        var select = box.querySelector('[data-album]');
        var fresh = box.querySelector('[data-new-album]');
        var start = box.querySelector('[data-start]');
        var options = settings(box);
        var chosen = '';

        function toggle() {
            fresh.hidden = select.value !== '0';
        }
        select.addEventListener('change', toggle);
        toggle();

        options.album = function () {
            if (select.value !== '0') {
                return Promise.resolve(select.value);
            }
            var data = new FormData();
            data.append('pms_token', options.token);
            data.append('title', box.querySelector('[data-title]').value);
            data.append('date', box.querySelector('[data-date]').value);
            data.append('intern', box.querySelector('[data-intern]').checked ? '1' : '');
            return fetch(box.getAttribute('data-album-url'), { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) {
                    return response.json();
                }).then(function (result) {
                    if (result.error) {
                        throw new Error(result.error);
                    }
                    return String(result.id);
                });
        };
        options.finished = function (succeeded) {
            var shared = window.PMS_SHARED;
            var li = document.createElement('li');
            var link = document.createElement('a');
            link.href = box.getAttribute('data-edit-url').replace(/edit=0\b/, 'edit=' + chosen);
            link.textContent = 'Zum Album';
            li.textContent = succeeded + ' Bild(er) in der Galerie. ';
            li.appendChild(link);
            options.list.appendChild(li);
            if (succeeded > 0 && shared) {
                shared.done();
            }
        };

        var add = uploader(options);
        start.addEventListener('click', function () {
            var shared = window.PMS_SHARED;
            if (!shared) {
                return;
            }
            start.disabled = true;
            var album = options.album;
            // Resolve once: the created album is used for every picture
            var resolved = album().then(function (id) {
                chosen = id;
                return id;
            });
            options.album = function () {
                return resolved;
            };
            add(shared.files).catch(function () {
                // The rows show why (no title?); the next click tries again
                start.disabled = false;
                options.album = album;
            });
        });
    }

    /** "All" / "none" for a column of checkboxes in the import list. */
    function initChecks(bar) {
        var form = bar.closest('form');
        var count = bar.querySelector('[data-check-count]');

        function boxes(name) {
            return form.querySelectorAll('input[type=checkbox][name^="' + name + '["]:not(:disabled)');
        }
        function update() {
            var chosen = Array.prototype.filter.call(boxes('import'), function (box) {
                return box.checked;
            }).length;
            count.textContent = chosen === 1 ? '1 Album gewählt' : chosen + ' Alben gewählt';
        }

        bar.hidden = false;
        bar.addEventListener('click', function (event) {
            var button = event.target.closest('[data-check]');
            if (!button) {
                return;
            }
            var value = button.getAttribute('data-value') === '1';
            boxes(button.getAttribute('data-check')).forEach(function (box) {
                box.checked = value;
            });
            update();
        });
        form.addEventListener('change', update);
        update();
    }

    /**
     * Face detector (face-api, shipped with the module), loaded on demand:
     * script and model only come when pictures are to be rated. The model
     * is read through module_asset.php, so its weights are decoded here
     * instead of letting face-api resolve file paths.
     */
    var detector = null;
    function loadDetector(box) {
        if (detector) {
            return detector;
        }
        detector = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = box.getAttribute('data-script');
            script.onload = resolve;
            script.onerror = function () {
                reject(new Error('Die Erkennung ließ sich nicht laden.'));
            };
            document.head.appendChild(script);
        }).then(function () {
            return window.faceapi.tf.ready();
        }).then(function () {
            return Promise.all([
                fetch(box.getAttribute('data-model')).then(function (r) { return r.json(); }),
                fetch(box.getAttribute('data-weights')).then(function (r) { return r.arrayBuffer(); })
            ]);
        }).then(function (loaded) {
            var specs = loaded[0].reduce(function (all, group) { return all.concat(group.weights); }, []);
            var weights = window.faceapi.tf.io.decodeWeights(loaded[1], specs);
            return window.faceapi.nets.ssdMobilenetv1.loadFromWeightMap(weights);
        });
        detector.catch(function () {
            detector = null;
        });
        return detector;
    }

    function countFaces(url) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.onload = function () {
                resolve(img);
            };
            img.onerror = function () {
                reject(new Error('Bild nicht ladbar'));
            };
            img.src = url;
        }).then(function (img) {
            return window.faceapi.detectAllFaces(img, new window.faceapi.SsdMobilenetv1Options({ minConfidence: 0.4, maxResults: 100 }));
        }).then(function (faces) {
            return faces.length;
        });
    }

    /** Rates the open pictures one by one, then reloads to show the scores. */
    function initRate(box) {
        var status = box.querySelector('[data-rate-status]');
        var button = box.querySelector('[data-rate-start]');
        var open = parseInt(box.getAttribute('data-open'), 10) || 0;
        var running = false;

        function rate(item) {
            return countFaces(item.url).catch(function () {
                return -2;
            }).then(function (faces) {
                var data = new FormData();
                data.append('pms_token', box.getAttribute('data-token'));
                data.append('id', String(item.id));
                data.append('faces', String(faces));
                return fetch(box.getAttribute('data-rate'), { method: 'POST', body: data, credentials: 'same-origin' });
            });
        }

        function run() {
            if (running || open === 0) {
                return;
            }
            running = true;
            if (button) {
                button.disabled = true;
            }
            var done = 0;
            status.textContent = 'Erkennung wird geladen …';
            loadDetector(box).then(function next() {
                return fetch(box.getAttribute('data-list'), { credentials: 'same-origin' }).then(function (r) {
                    return r.json();
                }).then(function (list) {
                    if (!list.items || list.items.length === 0) {
                        return;
                    }
                    var before = done;
                    var chain = Promise.resolve();
                    list.items.forEach(function (item) {
                        chain = chain.then(function () {
                            return rate(item);
                        }).then(function (response) {
                            if (response.ok) {
                                done++;
                            }
                            status.textContent = 'Bewertet: ' + done + ' von ' + open;
                        });
                    });
                    // Stop if a whole batch failed instead of asking again forever
                    return chain.then(function () {
                        return done > before ? next() : undefined;
                    });
                });
            }).then(function () {
                status.textContent = done + ' Bilder bewertet.';
                if (done > 0) {
                    setTimeout(function () {
                        location.reload();
                    }, 800);
                }
            }, function (error) {
                status.textContent = error.message || 'Die Bewertung ist fehlgeschlagen.';
                running = false;
                if (button) {
                    button.disabled = false;
                }
            });
        }

        if (button) {
            button.addEventListener('click', run);
        }
        if (box.hasAttribute('data-autostart')) {
            run();
        }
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
        document.querySelectorAll('[data-galerie-share]').forEach(initShare);
        document.querySelectorAll('[data-galerie-checks]').forEach(initChecks);
        document.querySelectorAll('[data-galerie-rate]').forEach(initRate);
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
