<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'

type Val = string | number | null
type Policy = Record<string, Val>

const flagGroups: { title: string; hint: string; flags: [string, string][] }[] = [
  { title: 'Analyses désactivées', hint: 'Le message n’est pas analysé du tout.', flags: [
    ['bypass_virus_checks', 'Virus'], ['bypass_spam_checks', 'Spam'], ['bypass_banned_checks', 'Pièces interdites'], ['bypass_header_checks', 'En-têtes invalides'] ] },
  { title: 'Livrer malgré la détection', hint: 'Le message détecté est quand même remis au destinataire.', flags: [
    ['virus_lover', 'Virus'], ['spam_lover', 'Spam'], ['banned_files_lover', 'Pièces interdites'], ['bad_header_lover', 'En-têtes invalides'] ] },
  { title: 'Prévenir le destinataire', hint: 'Envoie une notification quand un message est bloqué.', flags: [
    ['warnvirusrecip', 'Virus'], ['warnbannedrecip', 'Pièces interdites'], ['warnbadhrecip', 'En-têtes invalides'] ] },
]
const levels: [string, string][] = [
  ['spam_tag_level', 'Marquage (tag)'], ['spam_tag2_level', 'Spam (tag2)'], ['spam_kill_level', 'Rejet (kill)'],
  ['spam_quarantine_cutoff_level', 'Limite de quarantaine'], ['spam_dsn_cutoff_level', 'Limite de notification (DSN)'],
]
const editable = ['policy_name', 'spam_subject_tag2', 'message_size_limit', 'spam_modifies_subj', ...flagGroups.flatMap((g) => g.flags.map((f) => f[0])), ...levels.map((l) => l[0])]
const errors: Record<string, string> = {
  duplicate: 'Une politique porte déjà ce nom.', invalid_policy_name: 'Le nom est obligatoire (255 caractères max).',
  forbidden: 'Réservé au super-administrateur.', unauthenticated: 'Session expirée, reconnectez-vous.', not_found: 'Politique introuvable.',
}

const list = ref<{ id: number; name: string; users: number }[]>([])
const current = ref<number | 'new' | null>(null)
const form = ref<Policy>({})
const orig = ref<Policy>({}) // réactif : `dirty` doit se recalculer après une sauvegarde
const notice = ref('')
const error = ref('')
const busy = ref(false)

async function api(method: string, url: string, body?: unknown) {
  const r = await fetch(url, { method, headers: body ? { 'Content-Type': 'application/json' } : {}, body: body ? JSON.stringify(body) : undefined })
  const data = await r.json().catch(() => ({}))
  if (!r.ok) {
    const e = data.error as string | undefined
    throw new Error(errors[e ?? ''] ?? (e?.startsWith('invalid_') ? `Valeur invalide (${e.slice(8)}).` : 'Erreur serveur'))
  }
  return data
}

async function loadList() {
  list.value = await api('GET', '/api/policies')
}
async function select(id: number | 'new') {
  notice.value = error.value = ''
  try {
    if (id === 'new') {
      orig.value = { policy_name: '' }
      form.value = { policy_name: '' }
    } else {
      orig.value = await api('GET', `/api/policies/${id}`)
      form.value = { ...orig.value }
    }
    current.value = id
  } catch (e) {
    error.value = (e as Error).message
  }
}

const setFlag = (k: string, on: boolean) => (form.value[k] = on ? 'Y' : 'N')
// Champ numérique vide -> NULL (Amavis retombe alors sur sa valeur par défaut).
const setNum = (k: string, v: string) => (form.value[k] = v.trim() === '' ? null : Number(v))

// On n'envoie que ce qui a changé : un champ NULL non touché reste NULL (≠ 'N' pour Amavis).
const changes = computed(() => Object.fromEntries(editable.filter((k) => k in form.value && form.value[k] !== orig.value[k]).map((k) => [k, form.value[k]])))
const dirty = computed(() => Object.keys(changes.value).length > 0)
const badNum = computed(() => [...levels.map((l) => l[0]), 'message_size_limit'].some((k) => typeof form.value[k] === 'number' && Number.isNaN(form.value[k])))

async function save() {
  notice.value = error.value = ''
  busy.value = true
  try {
    if (current.value === 'new') {
      const { id } = await api('POST', '/api/policies', changes.value)
      await loadList()
      await select(id)
      notice.value = 'Politique créée.'
    } else {
      await api('PUT', `/api/policies/${current.value}`, changes.value)
      orig.value = { ...form.value }
      await loadList()
      notice.value = 'Politique enregistrée.'
    }
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  try {
    await loadList()
    if (list.value.length) await select(list.value[0].id)
  } catch (e) {
    error.value = (e as Error).message
  }
})
</script>

<template>
  <section class="card panel">
    <div class="head">
      <div>
        <h2>Politiques Amavis</h2>
        <p class="muted">Règles de filtrage appliquées aux utilisateurs. Un champ laissé vide utilise la valeur par défaut d’Amavis.</p>
      </div>
      <div class="pick">
        <select :value="current ?? ''" aria-label="Politique" @change="select(($event.target as HTMLSelectElement).value === 'new' ? 'new' : Number(($event.target as HTMLSelectElement).value))">
          <option v-for="p in list" :key="p.id" :value="p.id">{{ p.name }} ({{ p.users }})</option>
          <option value="new">+ Nouvelle politique…</option>
        </select>
      </div>
    </div>

    <p v-if="notice" class="alert ok" role="status">{{ notice }}</p>
    <p v-if="error" class="alert" role="alert">{{ error }}</p>

    <form v-if="current !== null" class="form" @submit.prevent="save">
      <label class="field">
        <span>Nom</span>
        <input :value="form.policy_name" required maxlength="255" @input="form.policy_name = ($event.target as HTMLInputElement).value" />
      </label>

      <fieldset v-for="g in flagGroups" :key="g.title">
        <legend>{{ g.title }}</legend>
        <p class="muted hint">{{ g.hint }}</p>
        <div class="checks">
          <label v-for="[k, label] in g.flags" :key="k" class="check">
            <input type="checkbox" :checked="form[k] === 'Y'" @change="setFlag(k, ($event.target as HTMLInputElement).checked)" />
            {{ label }}
          </label>
        </div>
      </fieldset>

      <fieldset>
        <legend>Seuils de score anti-spam</legend>
        <div class="grid">
          <label v-for="[k, label] in levels" :key="k" class="field">
            <span>{{ label }}</span>
            <input type="number" step="any" :value="form[k] ?? ''" placeholder="défaut" @input="setNum(k, ($event.target as HTMLInputElement).value)" />
          </label>
        </div>
      </fieldset>

      <fieldset>
        <legend>Messages et sujet</legend>
        <div class="grid">
          <label class="field">
            <span>Taille maximale (octets)</span>
            <input type="number" min="0" step="1" :value="form.message_size_limit ?? ''" placeholder="défaut" @input="setNum('message_size_limit', ($event.target as HTMLInputElement).value)" />
          </label>
          <label class="field">
            <span>Préfixe du sujet (spam)</span>
            <input maxlength="64" placeholder="***SPAM***" :value="form.spam_subject_tag2 ?? ''" @input="form.spam_subject_tag2 = ($event.target as HTMLInputElement).value || null" />
          </label>
        </div>
        <label class="check">
          <input type="checkbox" :checked="form.spam_modifies_subj === 'Y'" @change="setFlag('spam_modifies_subj', ($event.target as HTMLInputElement).checked)" />
          Ajouter le préfixe au sujet des spams
        </label>
      </fieldset>

      <div class="actions">
        <button type="submit" class="btn-primary" :disabled="busy || !dirty || badNum">{{ current === 'new' ? 'Créer la politique' : 'Enregistrer' }}</button>
        <button v-if="dirty" type="button" @click="select(current!)">Annuler</button>
      </div>
    </form>
  </section>
</template>

<style scoped>
.panel { padding: 1.5rem; display: grid; gap: 1.1rem; }
.head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; }
.head h2 { font-size: 1.2rem; }
.head p { margin: 0.2rem 0 0; font-size: 0.9rem; max-width: 46ch; }
select { padding: 0.55rem 0.7rem; font: inherit; color: var(--text); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-sm); }
.form { display: grid; gap: 1.1rem; }
fieldset { margin: 0; padding: 1rem 1.1rem; display: grid; gap: 0.7rem; border: 1px solid var(--border); border-radius: var(--radius-sm); min-width: 0; }
legend { padding: 0 0.4rem; font-weight: 600; font-size: 0.92rem; }
.hint { margin: -0.3rem 0 0; font-size: 0.84rem; }
.field { display: grid; gap: 0.3rem; }
.field span { font-size: 0.82rem; color: var(--muted); font-weight: 500; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0.8rem; }
.checks { display: flex; flex-wrap: wrap; gap: 0.5rem 1.4rem; }
.check { display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.92rem; cursor: pointer; }
.check input { width: 1.05rem; height: 1.05rem; accent-color: var(--accent); }
.actions { display: flex; gap: 0.6rem; }
.alert.ok { color: var(--ok); background: color-mix(in srgb, var(--ok) 12%, transparent); border-color: transparent; }
@media (max-width: 720px) { .panel { padding: 1rem; } fieldset { padding: 0.8rem; } }
</style>
