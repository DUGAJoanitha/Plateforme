<template>
  <div class="fixed bottom-4 right-4 z-[100] flex flex-col gap-2 w-80 max-w-[90vw]">
    <TransitionGroup name="toast">
      <button
        v-for="toast in toasts"
        :key="toast.id"
        class="text-left rounded-2xl shadow-xl overflow-hidden w-full"
        style="background:#ffffff;border:1px solid #e7e8ea"
        @click="onClick(toast)"
      >
        <div class="px-4 py-3 flex items-start gap-3">
          <div class="p-1.5 rounded-lg flex-shrink-0" style="background:rgba(74, 143, 168,0.1);color:#16215a">
            <LucideIcon name="Bell" class="w-4 h-4" />
          </div>
          <div class="min-w-0 flex-1">
            <p class="text-xs font-semibold text-on-surface truncate">{{ toast.title }}</p>
            <p v-if="toast.body" class="text-[11px] mt-0.5 line-clamp-2" style="color:#8a9099">{{ toast.body }}</p>
          </div>
          <span class="text-xs flex-shrink-0" style="color:#8a9099" @click.stop="dismiss(toast.id)">✕</span>
        </div>
      </button>
    </TransitionGroup>
  </div>
</template>

<script setup>
const { toasts, dismiss } = useToast()
const router = useRouter()

const onClick = (toast) => {
  dismiss(toast.id)
  if (toast.link) router.push(toast.link)
}
</script>

<style scoped>
.toast-enter-active,
.toast-leave-active {
  transition: all 0.25s ease;
}
.toast-enter-from {
  opacity: 0;
  transform: translateY(10px);
}
.toast-leave-to {
  opacity: 0;
  transform: translateX(20px);
}
</style>
