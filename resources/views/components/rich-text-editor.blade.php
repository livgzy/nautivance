@props(['wireModel', 'uploadModel' => 'editorImages'])

<div
    x-data="{
        quill: null,
        init() {
            // Quill menolak alamat blob: secara bawaan. Izinkan, karena gambar baru ditampilkan lewat alamat sementara browser.
            const Img = Quill.import('formats/image');
            if (!Img.__blobOk) {
                const original = Img.sanitize.bind(Img);
                Img.sanitize = (url) => (typeof url === 'string' && url.startsWith('blob:')) ? url : original(url);
                Img.__blobOk = true;
            }

            const self = this;

            this.quill = new Quill(this.$refs.editor, {
                theme: 'snow',
                modules: {
                    toolbar: {
                        container: [
                            ['bold', 'italic', 'underline'],
                            ['link', 'image'],
                            [{ list: 'ordered' }, { list: 'bullet' }],
                            ['blockquote'],
                            ['clean'],
                        ],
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
                },
            });

            // isi awal dari value yang udah tersimpan (waktu mode edit)
            this.quill.root.innerHTML = $wire.get('{{ $wireModel }}') ?? '';

            // tiap ada perubahan di editor, sync balik ke property Livewire
            this.quill.on('text-change', () => {
                $wire.set('{{ $wireModel }}', this.quill.root.innerHTML, false);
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