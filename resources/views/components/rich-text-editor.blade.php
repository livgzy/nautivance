
@props(['wireModel'])

<div
    x-data="{
        quill: null,
        init() {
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
                            image: function () {
                                const input = document.createElement('input');
                                input.type = 'file';
                                input.accept = 'image/*';
                                input.onchange = async () => {
                                    const file = input.files[0];
                                    if (!file) return;

                                    const formData = new FormData();
                                    formData.append('image', file);

                                    const res = await fetch('{{ route('admin.media.upload') }}', {
                                        method: 'POST',
                                        headers: {
                                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                                        },
                                        body: formData,
                                    });
                                    const data = await res.json();

                                    const range = this.quill.getSelection(true);
                                    this.quill.insertEmbed(range.index, 'image', data.url);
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
        }
    }"
>
    <div x-ref="editor" style="min-height:320px; background:#fff"></div>
</div>