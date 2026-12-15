import { createRouter, createWebHistory } from 'vue-router'
import { useAdminStore } from '@/stores/admin'

const routes = [
  { path: '/login', name: 'login', component: () => import('@/views/LoginView.vue') },
  {
    path: '/',
    component: () => import('@/AppShell.vue'),
    redirect: '/dashboard',
    children: [
      { path: 'dashboard', name: 'dashboard', component: () => import('@/views/DashboardView.vue') },
      { path: 'live', name: 'live', component: () => import('@/views/LiveView.vue') },
      { path: 'record', name: 'record', component: () => import('@/views/RecordView.vue') },
      { path: 'relay', name: 'relay', component: () => import('@/views/RelaySourcesView.vue') },
      { path: 'settings', name: 'settings', component: () => import('@/views/SettingsView.vue') },
    ],
  },
]

export const router = createRouter({
  history: createWebHistory('/admin/'),
  routes,
})

router.beforeEach((to) => {
  const store = useAdminStore()
  if (to.name !== 'login' && !store.token) return { name: 'login' }
  if (to.name === 'login' && store.token) return { name: 'dashboard' }
  return true
})
