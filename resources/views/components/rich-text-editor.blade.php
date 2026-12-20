@props(['wireModel', 'uploadModel' => 'editorImages'])

<div
    x-data="{
        quill: null,
        v2: false,

        html() {
            const q = this.quill;
            if (!this.v2) return q.root.innerHTML;
            return q.getSemanticHTML()
                .replace(/<temporary\b[^>]*><\/temporary>/g, '')
                .replace(/&amp;nbsp;/g, ' ')
                .replace(/(?:<p><\/p>)+$/, '');
        },

        init() {
            const self = this;
            this.v2 = (Quill.version || '').startsWith('2.');
            const hasTable = this.v2 && !!window.QuillTableBetter;

            // Quill menolak alamat blob: secara bawaan. Izinkan, karena gambar baru ditampilkan lewat alamat sementara browser.
            const Img = Quill.import('formats/image');
            if (!Img.__blobOk) {
                const original = Img.sanitize.bind(Img);
                Img.sanitize = (url) => (typeof url === 'string' && url.startsWith('blob:')) ? url : original(url);
                Img.__blobOk = true;
            }

            if (hasTable && !Quill.__nautivanceTable) {
                Quill.register({ 'modules/table-better': window.QuillTableBetter }, true);
                Quill.__nautivanceTable = true;
            }

            const toolbar = [
                [{ header: [2, 3, 4, false] }, { size: ['small', false, 'large', 'huge'] }],
                ['bold', 'italic', 'underline', 'strike'],
                ...(this.v2 ? [[{ color: [] }, { background: [] }]] : []),
                [{ script: 'sub' }, { script: 'super' }],
                [{ list: 'ordered' }, { list: 'bullet' }, { indent: '-1' }, { indent: '+1' }],
                [{ align: [] }],
                ['link', 'image'],
                ['blockquote', 'code', 'code-block'],
                ...(hasTable ? [['table-better']] : []),
                ['clean'],
            ];

            const modules = {
                toolbar: {
                    container: toolbar,
                    handlers: {
                        // Gambar TIDAK disimpan ke storage di sini. Hanya ditampilkan di editor dan ditahan
                        // sebagai upload sementara; baru disimpan permanen ketika artikel disimpan.
                        image: function () {
                            const quill = this.quill;
                            const input = document.createElement('input');
                            input.type = 'file';
                            input.accept = 'image/jpeg,image/png,image/webp,image/gif';
                            input.onchange = () => {
                                const file = input.files[0];
                                if (!file) return;

                                if (!file.type.startsWith('image/')) {
                                    alert('File harus berupa gambar.');
                                    return;
                                }

                                if (file.size > 2 * 1024 * 1024) {
                                    alert('Ukuran gambar maksimal 2 MB.');
                                    return;
                                }

                                const blobUrl = URL.createObjectURL(file);
                                const id = blobUrl.split('/').pop();

                                const range = quill.getSelection(true);
                                quill.insertEmbed(range.index, 'image', blobUrl, 'user');
                                quill.setSelection(range.index + 1);

                                $wire.upload('{{ $uploadModel }}.' + id, file, () => {}, () => {
                                    self.removeImage(id);
                                    alert('Gambar gagal diunggah. Coba lagi.');
                                });
                            };
                            input.click();
                        },
                    },
                },
            };

            if (hasTable) {
                // Menu 'Table properties' dan 'Cell properties' sengaja tidak dipakai: keduanya menyimpan style inline
                // (warna, lebar, border) yang dibuang sanitizer, jadi hasilnya tidak akan muncul di halaman publik.
                modules.table = false;
                modules['table-better'] = {
                    language: 'en_US',
                    menus: ['column', 'row', 'merge', 'wrap', 'delete'],
                    toolbarTable: true,
                };
                modules.keyboard = { bindings: window.QuillTableBetter.keyboardBindings };
            }

            this.quill = new Quill(this.$refs.editor, { theme: 'snow', modules });

            // isi awal dari value yang udah tersimpan (waktu mode edit)
            const initial = $wire.get('{{ $wireModel }}') ?? '';
            if (initial) {
                if (this.v2) {
                    // updateContents (bukan setContents / innerHTML) supaya tabel tampil benar.
                    this.quill.updateContents(this.quill.clipboard.convert({ html: initial }), 'silent');
                    this.quill.setSelection(null);
                } else {
                    this.quill.root.innerHTML = initial;
                }
            }

            // tiap ada perubahan di editor, sync balik ke property Livewire
            this.quill.on('text-change', () => {
                $wire.set('{{ $wireModel }}', this.html(), false);
            });
        },

        // Hapus gambar sementara dari editor (dipakai kalau upload gagal atau ditolak server).
        removeImage(id) {
            if (!id) return;
            this.quill.root.querySelectorAll('img').forEach((img) => {
                if (img.getAttribute('src')?.endsWith('/' + id)) {
                    const blot = Quill.find(img);
                    if (blot) this.quill.deleteText(this.quill.getIndex(blot), 1, 'user');
                }
            });
        }
    }"
    x-on:editor-image-rejected.window="removeImage($event.detail.id)"
>
    <div x-ref="editor" style="min-height:320px; background:#fff"></div>
</div>