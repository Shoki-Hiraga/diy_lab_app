{{-- =========================================================
     画像の事前変換（ブラウザ側で縮小・圧縮してから送信）
     ・写真を選んだ時点で、幅1200px以下・60KB以下の JPEG に変換し、
       フォーム内の <input type="file"> の中身を差し替える（送信量が大幅に減る）
     ・上限値は App\Services\ImageCompressor の定数（POST_MAX_WIDTH / POST_MAX_KB）と共通
     ・変換できない画像（古いブラウザ・未対応の形式など）は元の画像のまま送る
       → サーバー側（ImageCompressor）で従来どおり圧縮される
     ・送信ボタンを押した時点で変換中の画像があれば、終わってから自動で送信する
     ※既存のプレビュー・ブロック追加の処理より後に読み込むこと
     ========================================================= --}}
<script>
(() => {
    const MAX_WIDTH = @json(\App\Services\ImageCompressor::POST_MAX_WIDTH);
    const MAX_BYTES = @json(\App\Services\ImageCompressor::POST_MAX_KB) * 1024;

    // 変換の対象（サーバー側で受け付けている形式のみ）
    const TARGET_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    // JPEG 画質の候補（サーバー側と同じ 0.15〜0.90 を 0.05 刻み・昇順）
    const QUALITIES = Array.from({ length: 16 }, (_, i) => Math.round((0.15 + i * 0.05) * 100) / 100);

    // 変換待ちの上限。過ぎたら、その時点の画像（未変換なら元画像）で送信する
    const WAIT_LIMIT_MS = 30000;

    const done = new WeakSet();     // 変換済み（または変換をあきらめた）ファイル
    const tasks = new WeakMap();    // 元ファイル → 変換処理
    const running = new Set();      // 実行中の差し替え処理
    let queue = Promise.resolve();  // 端末のメモリを圧迫しないよう、1枚ずつ順番に変換する

    const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

    /* JPEG に書き出す
       ※canvas.toBlob（非同期）は、送信ボタンを押した直後などに処理が後回しにされ、
         1回あたり約1秒待たされることがあるため、すぐに結果が返る toDataURL を使う */
    function encodeJpeg(canvas, quality) {
        try {
            const dataUrl = canvas.toDataURL('image/jpeg', quality);
            const prefix = 'data:image/jpeg;base64,';
            if (!dataUrl.startsWith(prefix)) return null; // JPEG で書き出せないブラウザ

            const binary = atob(dataUrl.slice(prefix.length));
            const bytes = new Uint8Array(binary.length);
            for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);

            return new Blob([bytes], { type: 'image/jpeg' });
        } catch (e) {
            return null;
        }
    }

    /* 画像を読み込む（スマホ写真の向き＝EXIF の回転情報は反映した状態で） */
    async function loadImage(file) {
        if (typeof createImageBitmap === 'function') {
            try {
                const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
                return {
                    source: bitmap,
                    width: bitmap.width,
                    height: bitmap.height,
                    release: () => bitmap.close && bitmap.close(),
                };
            } catch (e) {
                // 下の方法で再挑戦
            }
        }

        const url = URL.createObjectURL(file);
        try {
            const img = new Image();
            await new Promise((resolve, reject) => {
                img.onload = resolve;
                img.onerror = reject;
                img.src = url;
            });
            return {
                source: img,
                width: img.naturalWidth,
                height: img.naturalHeight,
                release: () => URL.revokeObjectURL(url),
            };
        } catch (e) {
            URL.revokeObjectURL(url);
            return null;
        }
    }

    function outputName(name) {
        const base = String(name || '').replace(/\.[^./\\]+$/, '');
        return (base || 'image') + '.jpg';
    }

    /* 1枚を変換する。変換しない・できない場合は null（元の画像のまま送る） */
    async function convert(file) {
        if (!TARGET_TYPES.includes(file.type)) return null;

        const image = await loadImage(file);
        if (!image) return null;

        try {
            const { width, height } = image;
            if (!width || !height) return null;

            // すでに条件を満たす JPEG は、再変換で画質を落とさないようそのまま送る
            if (file.type === 'image/jpeg' && width <= MAX_WIDTH && file.size <= MAX_BYTES) return null;

            const scale = Math.min(1, MAX_WIDTH / width);
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(width * scale));
            canvas.height = Math.max(1, Math.round(height * scale));

            const ctx = canvas.getContext('2d');
            if (!ctx) return null;

            // 透過部分は白にする（サーバー側の変換と同じ）
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(image.source, 0, 0, canvas.width, canvas.height);

            // 上限の容量に収まる、いちばん高い画質を探す（二分探索）
            let low = 0;
            let high = QUALITIES.length - 1;
            let best = null;
            let smallest = null;

            while (low <= high) {
                const mid = (low + high) >> 1;
                const blob = encodeJpeg(canvas, QUALITIES[mid]);
                if (!blob) return null;
                await sleep(0); // 画面の操作が固まらないよう、1回ごとに処理を譲る

                if (blob.size <= MAX_BYTES) {
                    best = blob;
                    low = mid + 1;
                } else {
                    smallest = blob;
                    high = mid - 1;
                }
            }

            const blob = best || smallest;
            if (!blob) return null;

            return new File([blob], outputName(file.name), {
                type: 'image/jpeg',
                lastModified: Date.now(),
            });
        } finally {
            image.release();
        }
    }

    function enqueue(file) {
        if (!tasks.has(file)) {
            const task = queue.then(() => convert(file)).catch(() => null);
            queue = task;
            tasks.set(file, task);
        }
        return tasks.get(file);
    }

    /* 1つの <input type="file"> の中身を、変換後の画像に差し替える */
    async function optimizeInput(input) {
        const files = Array.from(input.files || []);
        if (files.length === 0 || files.every(file => done.has(file))) return;

        const results = await Promise.all(
            files.map(file => (done.has(file) ? file : enqueue(file).then(result => result || file)))
        );

        // 変換中に写真が変更・削除されていたら差し替えない（新しい写真は改めて変換する）
        const current = Array.from(input.files || []);
        if (current.length !== files.length || current.some((file, i) => file !== files[i])) return;

        files.forEach(file => done.add(file));
        results.forEach(file => done.add(file));

        if (results.every((file, i) => file === files[i])) return;

        const dt = new DataTransfer();
        results.forEach(file => dt.items.add(file));
        input.files = dt.files;
    }

    function fileInputs(form) {
        return Array.from(form.querySelectorAll('input[type="file"]'));
    }

    function needsWork(form) {
        return fileInputs(form).some(input => Array.from(input.files || []).some(file => !done.has(file)));
    }

    function scan(form) {
        fileInputs(form).forEach(input => {
            const job = optimizeInput(input).catch(() => {});
            running.add(job);
            job.then(() => running.delete(job));
        });
    }

    function showStatus(visible) {
        let box = document.getElementById('image-optimize-status');

        if (!visible) {
            if (box) box.remove();
            return;
        }

        if (!box) {
            // 画面下の保存ボタン（フローティング）に重ならないよう、その上に表示する
            const bar = document.querySelector('.floating-actions');
            const barTop = bar ? bar.getBoundingClientRect().top : 0;
            const bottom = barTop > 0 ? Math.max(16, window.innerHeight - barTop + 12) : 96;

            box = document.createElement('div');
            box.id = 'image-optimize-status';
            box.setAttribute('role', 'status');
            box.textContent = '画像を準備中…完了後に自動で保存します';
            box.style.cssText = [
                'position:fixed', 'left:50%', 'bottom:' + bottom + 'px', 'transform:translateX(-50%)',
                'z-index:10000', 'background:rgba(0,0,0,.8)', 'color:#fff',
                'padding:10px 16px', 'border-radius:12px', 'font-size:14px', 'line-height:1.5',
                'text-align:center', 'width:max-content', 'max-width:calc(100% - 32px)',
            ].join(';');
            document.body.appendChild(box);
        }
    }

    function submitForm(form, submitter) {
        if (typeof form.requestSubmit === 'function') {
            try {
                if (submitter && submitter.form === form) {
                    form.requestSubmit(submitter);
                } else {
                    form.requestSubmit();
                }
                return;
            } catch (e) {
                // 下の方法で送信
            }
        }

        // requestSubmit 未対応のブラウザ：押されたボタンの値（下書き／投稿）を付けて送信
        if (submitter && submitter.name) {
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = submitter.name;
            hidden.value = submitter.value;
            form.appendChild(hidden);
        }
        form.submit();
    }

    function init(form) {
        if (!form) return;

        // ファイルの差し替えができないブラウザは、従来どおり元画像で送る
        try {
            new DataTransfer();
        } catch (e) {
            return;
        }

        let lastSubmitter = null;
        let busy = false;
        let bypass = false;

        // 押された送信ボタン（下書き／投稿）を覚えておく（SubmitEvent.submitter 未対応のブラウザ向け）
        document.addEventListener('click', e => {
            const button = e.target.closest && e.target.closest('button[type="submit"], input[type="submit"]');
            if (button && button.form === form) lastSubmitter = button;
        }, true);

        // 写真が選ばれたら（ファイル選択・ドラッグ＆ドロップ）すぐに変換を始める
        // ※既存の処理（プレビュー・ブロック追加）が終わってから動くよう、少し遅らせる
        const schedule = () => setTimeout(() => scan(form), 0);
        form.addEventListener('change', e => {
            if (e.target.matches && e.target.matches('input[type="file"]')) schedule();
        });
        form.addEventListener('drop', schedule);

        form.addEventListener('submit', e => {
            // 変換が終わった後の送信
            if (bypass) {
                bypass = false;
                return;
            }

            // 変換待ちの間の二重送信を防ぐ
            if (busy) {
                e.preventDefault();
                return;
            }

            // 入力チェック（難易度・カテゴリ）で送信が止まった場合は、変換だけ進めておく
            if (e.defaultPrevented) {
                scan(form);
                return;
            }

            // すべて変換済みなら、そのまま送信
            if (!needsWork(form) && running.size === 0) return;

            e.preventDefault();
            const submitter = e.submitter || lastSubmitter;

            busy = true;
            showStatus(true);
            scan(form);

            Promise.race([Promise.all(Array.from(running)), sleep(WAIT_LIMIT_MS)]).then(() => {
                busy = false;
                showStatus(false);
                bypass = true;
                submitForm(form, submitter);
            });
        });
    }

    const start = () => init(document.getElementById('post-form') || document.getElementById('post-edit-form'));

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
</script>
