<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import Audit from './components/Audit.vue'
import History from './components/History.vue'
import Policies from './components/Policies.vue'
import Domains from './components/Domains.vue'
import Admins from './components/Admins.vue'
import Maintenance from './components/Maintenance.vue'
import Quarantine from './components/Quarantine.vue'
import Wblist from './components/Wblist.vue'

type Me = { username: string; role: 'global' | 'domain' | 'user'; domains: string[] }
const roleLabel = { global: 'Super-admin', domain: 'Admin de domaine', user: 'Utilisateur' }

const username = ref('')
const password = ref('')
const error = ref('')
const busy = ref(false)
const me = ref<Me | null>(null)
const view = ref<'quarantine' | 'history' | 'lists' | 'policies' | 'domains'>('quarantine')
const rev = ref(0) // incrémenté quand les domaines changent : recharge la carte Administrateurs

const initial = computed(() => (me.value?.username[0] ?? '?').toUpperCase())

async function login() {
  error.value = ''
  busy.value = true
  try {
    const r = await fetch('/api/login', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ username: username.value, password: password.value }),
    })
    if (r.ok) me.value = await r.json()
    else error.value = r.status === 429 ? 'Trop de tentatives. Réessayez dans 15 minutes.' : r.status === 403 ? 'Requête refusée (origine)' : 'Identifiant ou mot de passe invalide'
  } catch {
    error.value = 'Serveur injoignable'
  } finally {
    password.value = ''
    busy.value = false
  }
}

// Le serveur relit le compte à chaque requête : on se recale sur son rôle (au chargement, au retour sur l'onglet, chaque minute).
async function refresh() {
  try {
    const r = await fetch('/api/me')
    if (r.ok) {
      me.value = await r.json()
      if (me.value!.role !== 'global' && (view.value === 'policies' || view.value === 'domains')) view.value = 'quarantine'
    } else if (r.status === 401 && me.value) {
      me.value = null
      error.value = 'Session expirée ou droits retirés, reconnectez-vous.'
    }
  } catch { /* serveur injoignable : on garde l'état affiché */ }
}
let timer: ReturnType<typeof setInterval>
onMounted(() => { refresh(); timer = setInterval(refresh, 60_000); window.addEventListener('focus', refresh) })
onUnmounted(() => { clearInterval(timer); window.removeEventListener('focus', refresh) })

async function logout() {
  await fetch('/api/logout', { method: 'POST' })
  me.value = null
  view.value = 'quarantine' // l'onglet Politiques n'existe que pour un super-admin
}
</script>

<template>
  <div v-if="!me" class="auth">
    <form class="card login" @submit.prevent="login">
      <div class="logo" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="5" width="18" height="14" rx="2.5" /><path d="m4 7.5 8 6 8-6" />
        </svg>
      </div>
      <h1>PostVis Admin</h1>
      <p class="muted sub">Connectez-vous avec votre adresse e-mail</p>

      <label>Adresse e-mail
        <input v-model="username" type="email" autocomplete="username" required autofocus />
      </label>
      <label>Mot de passe
        <input v-model="password" type="password" autocomplete="current-password" required />
      </label>

      <p v-if="error" class="alert" role="alert">{{ error }}</p>
      <button class="btn-primary" :disabled="busy">{{ busy ? 'Connexion…' : 'Se connecter' }}</button>
    </form>
  </div>

  <template v-else>
    <header class="top">
      <div class="bar">
        <span class="brand">
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="3" y="5" width="18" height="14" rx="2.5" /><path d="m4 7.5 8 6 8-6" />
          </svg>
          <span class="name">PostVis Admin</span>
        </span>
        <nav class="nav" aria-label="Navigation">
          <button :class="{ on: view === 'quarantine' }" :aria-current="view === 'quarantine'" @click="view = 'quarantine'">Quarantaine</button>
          <button :class="{ on: view === 'history' }" :aria-current="view === 'history'" @click="view = 'history'">Historique</button>
          <button :class="{ on: view === 'lists' }" :aria-current="view === 'lists'" @click="view = 'lists'">Listes</button>
          <button v-if="me.role === 'global'" :class="{ on: view === 'policies' }" :aria-current="view === 'policies'" @click="view = 'policies'">Politiques</button>
          <button v-if="me.role === 'global'" :class="{ on: view === 'domains' }" :aria-current="view === 'domains'" @click="view = 'domains'">Administration</button>
        </nav>
        <span class="who">
          <span class="avatar" aria-hidden="true">{{ initial }}</span>
          <span class="id">
            <b>{{ me.username }}</b>
            <small class="muted">{{ roleLabel[me.role] }} · {{ me.domains.join(', ') }}</small>
          </span>
          <button @click="logout">Se déconnecter</button>
        </span>
      </div>
    </header>

    <main class="page">
      <Quarantine v-if="view === 'quarantine'" />
      <History v-else-if="view === 'history'" />
      <Policies v-else-if="view === 'policies'" />
      <div v-else-if="view === 'domains'" class="stack">
        <Domains @changed="rev++" />
        <Admins :key="rev" :self="me.username" />
        <Maintenance />
        <Audit />
      </div>
      <Wblist v-else :username="me.username" :role="me.role" />
    </main>
  </template>
</template>

<style scoped>
.auth { min-height: 100vh; display: grid; place-items: center; padding: 1rem; }
.login { width: 100%; max-width: 380px; padding: 2rem; display: grid; gap: 0.9rem; }
.logo {
  width: 48px; height: 48px; border-radius: 12px; display: grid; place-items: center;
  color: var(--accent); background: var(--accent-soft);
}
.login h1 { font-size: 1.5rem; }
.sub { margin: -0.4rem 0 0.4rem; }
label { display: grid; gap: 0.3rem; font-size: 0.85rem; font-weight: 500; }
.login button { margin-top: 0.3rem; padding: 0.7rem 1rem; }

.top { background: var(--surface); border-bottom: 1px solid var(--border); position: sticky; top: 0; z-index: 5; }
.bar { max-width: 980px; margin: 0 auto; padding: 0.7rem 1.25rem; display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
.brand { display: inline-flex; align-items: center; gap: 0.5rem; font-weight: 650; color: var(--accent); }
.who { display: inline-flex; align-items: center; gap: 0.75rem; }
.avatar {
  width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center;
  color: var(--on-accent); background: var(--accent); font-weight: 600;
}
.id { display: grid; line-height: 1.2; }
.id small { font-size: 0.78rem; }
.page { max-width: 980px; margin: 0 auto; padding: 1.5rem 1.25rem 3rem; }

.brand, .who button { white-space: nowrap; }
.stack { display: grid; gap: 1.25rem; }
/* Le menu a sa propre ligne : 5 onglets + une longue adresse ne tiennent pas dans 980 px. */
.bar { flex-wrap: wrap; }
.nav { display: inline-flex; gap: 0.25rem; order: 3; width: 100%; overflow-x: auto; scrollbar-width: none; }
.id { min-width: 0; }
.id span, .id small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 24rem; }
.who { margin-left: auto; min-width: 0; }
.nav button { border: 0; background: transparent; color: var(--muted); padding: 0.4rem 0.8rem; }
.nav button:hover:not(:disabled) { background: var(--surface-2); color: var(--text); }
.nav button.on { color: var(--accent); background: var(--accent-soft); }

@media (max-width: 640px) {
  .id, .avatar, .name { display: none; }
  /* 3 onglets : le menu passe sur sa propre ligne sous l'en-tête */
  .nav button { flex: 1 0 auto; }
  .nav button, .who button { padding: 0.4rem 0.6rem; font-size: 0.9rem; }
  .bar { padding: 0.6rem 1rem; }
  .page { padding: 1rem; }
}
</style>
