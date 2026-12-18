<script setup lang="ts">
import { onMounted, ref } from 'vue'

type D = { domain: string; description: string; max_aliases: number; max_mailboxes: number; max_quota: number; active: boolean; mailboxes: number; aliases: number; admins: number }

const errors: Record<string, string> = {
  duplicate: 'Ce domaine existe déjà.', invalid_domain: 'Nom de domaine invalide (ex. exemple.fr).',
  not_empty: 'Ce domaine contient encore des boîtes ou des alias : supprimez-les d’abord (iRedMail).',
  not_found: 'Domaine introuvable.', forbidden: 'Réservé au super-administrateur.', unauthenticated: 'Session expirée, reconnectez-vous.',
}
const emit = defineEmits<{ changed: [] }>()

const list = ref<D[]>([])
const notice = ref('')
const error = ref('')
const newName = ref('')
const newDesc = ref('')
const confirming = ref('')
const editing = ref<D | null>(null)
const form = ref({ description: '', max_mailboxes: 0, max_aliases: 0, max_quota: 0, active: true })
const dlg = ref<HTMLDialogElement>()

async function api(method: string, url: string, body?: unknown) {
  const r = await fetch(url, { method, headers: body ? { 'Content-Type': 'application/json' } : {}, body: body ? JSON.stringify(body) : undefined })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) throw new Error(errors[data.error] ?? (String(data.error ?? '').startsWith('invalid_') ? 'Valeur invalide.' : 'Erreur serveur'))
  return data
}
const run = async (fn: () => Promise<void>) => {
  notice.value = error.value = ''
  try { await fn() } catch (e) { error.value = (e as Error).message }
}
const load = async () => { list.value = await api('GET', '/api/domains') }

const add = () => run(async () => {
  await api('POST', '/api/domains', newDesc.value ? { domain: newName.value, description: newDesc.value } : { domain: newName.value })
  notice.value = `Domaine ${newName.value.trim().toLowerCase()} ajouté.`
  newName.value = newDesc.value = ''
  await load()
  emit('changed')
})

function edit(d: D) {
  error.value = ''
  editing.value = d
  form.value = { description: d.description, max_mailboxes: d.max_mailboxes, max_aliases: d.max_aliases, max_quota: d.max_quota, active: d.active }
  dlg.value?.showModal()
}
const save = () => run(async () => {
  const f = form.value
  if (![f.max_mailboxes, f.max_aliases, f.max_quota].every((n) => Number.isInteger(n) && n >= -1)) throw new Error('Les limites doivent être des entiers (0 = illimité, -1 = désactivé).')
  await api('PUT', `/api/domains/${editing.value!.domain}`, f)
  dlg.value?.close()
  notice.value = 'Domaine enregistré.'
  await load()
})

const remove = (d: D) => {
  if (confirming.value !== d.domain) { confirming.value = d.domain; return }
  confirming.value = ''
  return run(async () => {
    await api('DELETE', `/api/domains/${d.domain}`)
    notice.value = `Domaine ${d.domain} supprimé.`
    await load()
    emit('changed')
  })
}
const limit = (used: number, max: number) => (max === 0 ? `${used}` : max < 0 ? `${used} (désactivé)` : `${used} / ${max}`)

onMounted(() => run(load))
</script>

<template>
  <section class="card panel">
    <div>
      <h2>Domaines</h2>
      <p class="muted">Un domaine ne peut être supprimé que lorsqu’il ne contient plus aucune boîte ni alias.</p>
    </div>

    <form class="add" @submit.prevent="add">
      <input v-model="newName" placeholder="nouveau-domaine.fr" required aria-label="Nom du domaine" />
      <input v-model="newDesc" placeholder="Description (facultatif)" aria-label="Description" />
      <button class="btn-primary">Ajouter</button>
    </form>

    <p v-if="notice" class="alert ok" role="status">{{ notice }}</p>
    <p v-if="error && !editing?.domain" class="alert" role="alert">{{ error }}</p>

    <div class="scroll">
      <table>
        <thead><tr><th>Domaine</th><th class="num">Boîtes</th><th class="num">Alias</th><th class="num">Admins</th><th>Statut</th><th></th></tr></thead>
        <tbody>
          <tr v-for="d in list" :key="d.domain">
            <td class="name"><b>{{ d.domain }}</b><small v-if="d.description" class="muted">{{ d.description }}</small></td>
            <td class="num" data-l="Boîtes">{{ limit(d.mailboxes, d.max_mailboxes) }}</td>
            <td class="num" data-l="Alias">{{ limit(d.aliases, d.max_aliases) }}</td>
            <td class="num" data-l="Admins">{{ d.admins }}</td>
            <td><span class="chip" :class="d.active ? 'good' : 'neutral'">{{ d.active ? 'Actif' : 'Inactif' }}</span></td>
            <td class="act">
              <button @click="edit(d)">Modifier</button>
              <button :class="{ 'btn-danger': confirming === d.domain }" @click="remove(d)" @blur="confirming = ''">{{ confirming === d.domain ? 'Confirmer' : 'Supprimer' }}</button>
            </td>
          </tr>
          <tr v-if="!list.length"><td colspan="6" class="empty">Aucun domaine</td></tr>
        </tbody>
      </table>
    </div>

    <dialog ref="dlg" @click.self="dlg?.close()" @close="editing = null">
      <form v-if="editing" class="edit" @submit.prevent="save">
        <h3>{{ editing.domain }}</h3>
        <label class="field"><span>Description</span><input v-model="form.description" maxlength="1000" /></label>
        <div class="grid">
          <label class="field"><span>Boîtes max</span><input v-model.number="form.max_mailboxes" type="number" min="-1" step="1" /></label>
          <label class="field"><span>Alias max</span><input v-model.number="form.max_aliases" type="number" min="-1" step="1" /></label>
          <label class="field"><span>Quota max par boîte</span><input v-model.number="form.max_quota" type="number" min="-1" step="1" /></label>
        </div>
        <p class="muted hint">0 = illimité, -1 = désactivé.</p>
        <label class="check"><input v-model="form.active" type="checkbox" /> Domaine actif</label>
        <p v-if="error" class="alert" role="alert">{{ error }}</p>
        <div class="actions"><button type="submit" class="btn-primary">Enregistrer</button><button type="button" @click="dlg?.close()">Annuler</button></div>
      </form>
    </dialog>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
h2 { font-size: 1.2rem; }
.panel > div > p { margin: 0.2rem 0 0; font-size: 0.9rem; }
.add { display: grid; grid-template-columns: 1fr 1.4fr auto; gap: 0.6rem; }
.scroll { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-sm); }
table { width: 100%; border-collapse: collapse; }
th { text-align: left; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--muted); background: var(--surface-2); }
th, td { padding: 0.6rem 0.8rem; vertical-align: middle; }
td { border-top: 1px solid var(--border); font-size: 0.9rem; }
.num { text-align: right; white-space: nowrap; }
.name { display: grid; }
.name small { font-size: 0.8rem; }
.act { white-space: nowrap; text-align: right; }
.act button { margin-left: 0.4rem; padding: 0.35rem 0.7rem; font-size: 0.85rem; }
.empty { text-align: center; color: var(--muted); padding: 2rem; }
.chip { display: inline-block; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.78rem; }
.chip.good { color: var(--ok); background: color-mix(in srgb, var(--ok) 14%, transparent); }
.chip.neutral { color: var(--muted); background: var(--surface-2); }
.alert.ok { color: var(--ok); background: color-mix(in srgb, var(--ok) 12%, transparent); border-color: transparent; }
dialog { width: min(480px, calc(100vw - 2rem)); padding: 1.4rem; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); }
dialog::backdrop { background: rgb(0 0 0 / 0.45); }
.edit { display: grid; gap: 0.9rem; }
.edit h3 { font-size: 1.1rem; }
.field { display: grid; gap: 0.3rem; }
.field span { font-size: 0.82rem; color: var(--muted); font-weight: 500; }
.grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.7rem; }
.hint { margin: -0.4rem 0 0; font-size: 0.82rem; }
.check { display: inline-flex; align-items: center; gap: 0.5rem; }
.check input { width: 1.05rem; height: 1.05rem; accent-color: var(--accent); }
.actions { display: flex; gap: 0.6rem; }
@media (max-width: 720px) {
  .panel { padding: 1rem; }
  .add { grid-template-columns: 1fr; }
  .grid { grid-template-columns: 1fr; }
  .scroll { border: 0; overflow: visible; }
  .scroll thead { display: none; }
  .scroll table, .scroll tbody { display: block; }
  .scroll tbody tr { display: grid; grid-template-columns: 1fr 1fr; gap: 0.3rem 0.8rem; padding: 0.8rem 0.2rem; border-top: 1px solid var(--border); }
  .scroll td { border: 0; padding: 0; text-align: left; }
  .scroll .name { grid-column: 1 / -1; }
  .scroll td[data-l]::before { content: attr(data-l) ' : '; color: var(--muted); font-size: 0.8rem; }
  .scroll .act { grid-column: 1 / -1; text-align: left; margin-top: 0.3rem; }
  .scroll .act button { margin: 0 0.4rem 0 0; }
  .scroll .empty { grid-column: 1 / -1; text-align: center; }
}
</style>
