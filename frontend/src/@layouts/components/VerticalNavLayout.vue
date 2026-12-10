<script>
import { useLayouts } from '@layouts'
import { VerticalNav } from '@layouts/components'

export default defineComponent({
  props: {
    navItems: {
      type: Array,
      required: true,
    },
    verticalNavAttrs: {
      type: Object,
      default: () => ({}),
    },
  },
  setup(props, { slots }) {
    const { y: windowScrollY } = useWindowScroll()
    const { width: windowWidth } = useWindowSize()
    const { _layoutClasses: layoutClasses, isLessThanOverlayNavBreakpoint, isNavbarBlurEnabled } = useLayouts()
    const route = useRoute()
    const readUserDataFromStorage = () => JSON.parse(localStorage.getItem('user_data') || 'null')
    const userData = ref(readUserDataFromStorage())
    const isOverlayNavActive = ref(false)
    const isLayoutOverlayVisible = ref(false)
    const toggleIsOverlayNavActive = useToggle(isOverlayNavActive)

    const syncUserData = event => {
      if (event && Object.prototype.hasOwnProperty.call(event, 'detail'))
        userData.value = event.detail
      else
        userData.value = readUserDataFromStorage()
    }

    onMounted(() => {
      window.addEventListener('user-data-updated', syncUserData)
      window.addEventListener('storage', syncUserData)
    })

    onBeforeUnmount(() => {
      window.removeEventListener('user-data-updated', syncUserData)
      window.removeEventListener('storage', syncUserData)
    })


    // ℹ️ This is alternative to below two commented watcher
    // We want to show overlay if overlay nav is visible and want to hide overlay if overlay is hidden and vice versa.
    syncRef(isOverlayNavActive, isLayoutOverlayVisible)

    // watch(isOverlayNavActive, value => {
    //   // Sync layout overlay with overlay nav
    //   isLayoutOverlayVisible.value = value
    // })
    // watch(isLayoutOverlayVisible, value => {
    //   // If overlay is closed via click, close hide overlay nav
    //   if (!value) isOverlayNavActive.value = false
    // })
    // ℹ️ Hide overlay if user open overlay nav in <md and increase the window width without closing overlay nav
    watch(windowWidth, value => {
      if (!isLessThanOverlayNavBreakpoint.value(value) && isLayoutOverlayVisible.value)
        isLayoutOverlayVisible.value = false
    })

    const router = useRouter()
    const isSettingsRoute = computed(() => route.path.startsWith('/dashboard/settings'))
    const shallShowPageLoading = ref(false)
    
    return () => {
      const verticalNavAttrs = toRef(props, 'verticalNavAttrs')
      const { wrapper: verticalNavWrapper, wrapperProps: verticalNavWrapperProps, ...additionalVerticalNavAttrs } = verticalNavAttrs.value


      // 👉 Vertical nav
      const verticalNav = h(VerticalNav, { isOverlayNavActive: isOverlayNavActive.value, toggleIsOverlayNavActive, navItems: props.navItems, ...additionalVerticalNavAttrs }, {
        'nav-header': slots['vertical-nav-header']?.(),
        'before-nav-items': slots['before-vertical-nav-items']?.(),
      })


      // 👉 Navbar
      const navbarStyle = isSettingsRoute.value ? 'background: #fff !important; background-color: #fff !important;' : undefined
      const navbarContentStyle = isSettingsRoute.value ? 'background: #fff !important; background-color: #fff !important;' : undefined

      // With a scheduled deletion: remove bottom padding on desktop settings route
      const hasScheduledDeletion = userData.value?.roles?.[0]?.name === 'Supplier' && userData.value?.supplier?.deletion_scheduled_at != null
      const isDesktop = !isLessThanOverlayNavBreakpoint.value(windowWidth.value)
      const removeNavbarBottomPadding = hasScheduledDeletion && (!isDesktop || isSettingsRoute.value)
      const navbarFinalStyle = [navbarStyle, removeNavbarBottomPadding ? 'padding-bottom: 0 !important;' : undefined].filter(Boolean).join(' ') || undefined

      const navbar = h('header', { class: ['layout-navbar', { 'navbar-blur': isNavbarBlurEnabled.value, 'settings-route': isSettingsRoute.value }], style: navbarFinalStyle }, [
        h('div', { class: 'navbar-content-container', style: navbarContentStyle }, slots.navbar?.({
          toggleVerticalOverlayNavActive: toggleIsOverlayNavActive,
        })),
      ])


      // 👉 Content area
      let mainChildren = slots.default?.()

      // 💡 Only show loading and attach `beforeEach` & `afterEach` hooks if `content-loading` slot is used
      if (slots['content-loading']) {
        router.beforeEach(() => {
          console.info('setting to true')
          shallShowPageLoading.value = true
        })
        router.afterEach(() => {
          console.info('setting to false')
          shallShowPageLoading.value = false
        })
        mainChildren = shallShowPageLoading.value ? slots['content-loading']?.() : slots.default?.()
      }
      const main = h('main', { class: 'layout-page-content' }, h('div', { class: 'page-content-container' }, mainChildren))


      // 👉 Footer
      const footer = h('footer', { class: 'layout-footer' }, [
        h('div', { class: 'footer-content-container' }, slots.footer?.()),
      ])


      // 👉 Overlay
      const layoutOverlay = h('div', {
        class: ['layout-overlay', { visible: isLayoutOverlayVisible.value }],
        onClick: () => { isLayoutOverlayVisible.value = !isLayoutOverlayVisible.value },
      })

      return h('div', { class: ['layout-wrapper', ...layoutClasses.value(windowWidth.value, windowScrollY.value)] }, [
        verticalNavWrapper ? h(verticalNavWrapper, verticalNavWrapperProps, { default: () => verticalNav }) : verticalNav,
        h('div', { class: 'layout-content-wrapper' }, [
          navbar,
          main,
          //footer,
        ]),
        layoutOverlay,
      ])
    }
  },
})
</script>

<style lang="scss">
@use "@configured-variables" as variables;
@use "@layouts/styles/placeholders";
@use "@layouts/styles/mixins";

.layout-wrapper.layout-nav-type-vertical {
  // TODO(v2): Check why we need height in vertical nav & min-height in horizontal nav
  block-size: 100%;

  .layout-content-wrapper {
    display: flex;
    flex-direction: column;
    flex-grow: 1;
    min-block-size: calc(var(--vh, 1vh) * 100);
    transition: padding-inline-start 0.2s ease-in-out;
    will-change: padding-inline-start;
  }

  .layout-navbar {
    z-index: variables.$layout-vertical-nav-layout-navbar-z-index;

    &.settings-route {
      //background-color: #fff !important;

      .navbar-content-container {
        background-color: #fff !important;        
      }

      @media (min-width: 1024px) {
        border-bottom: 1px solid #E7E7E7;
      }
    }

    .navbar-content-container {
      block-size: variables.$layout-vertical-nav-navbar-height;
    }

    @at-root {
      .layout-wrapper.layout-nav-type-vertical {
        .layout-navbar {
          @if variables.$layout-vertical-nav-navbar-is-contained {
            @include mixins.boxed-content;
          } @else {
            .navbar-content-container {
              @include mixins.boxed-content;
            }
          }
        }
      }
    }
  }

  &.layout-navbar-sticky .layout-navbar {
    @extend %layout-navbar-sticky;
  }

  &.layout-navbar-hidden .layout-navbar {
    @extend %layout-navbar-hidden;
  }

  // 👉 Footer
  .layout-footer {
    @include mixins.boxed-content;
  }

  // 👉 Layout overlay
  .layout-overlay {
    position: fixed;
    z-index: variables.$layout-overlay-z-index;
    background-color: rgb(0 0 0 / 60%);
    cursor: pointer;
    inset: 0;
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.25s ease-in-out;
    will-change: transform;

    &.visible {
      opacity: 1;
      pointer-events: auto;
    }
  }

  &:not(.layout-overlay-nav) .layout-content-wrapper {
    //padding-inline-start: variables.$layout-vertical-nav-width;
    padding-inline-start: 0;
  }

  &:not(.layout-overlay-nav) .layout-page-content {
    padding-inline-start: variables.$layout-vertical-nav-width + 20px;
  }

  // Adjust right column pl when vertical nav is collapsed
  &.layout-vertical-nav-collapsed .layout-content-wrapper {
    //padding-inline-start: variables.$layout-vertical-nav-collapsed-width;
    padding-inline-start: 0;
  }

  &.layout-vertical-nav-collapsed .layout-page-content {
    padding-inline-start: variables.$layout-vertical-nav-collapsed-width + 16px !important;
  }

  &.layout-vertical-nav-collapsed .nav-link > :first-child {
    margin: 0 26px !important;
  }

  &.layout-vertical-nav-collapsed .layout-vertical-nav:not(.hovered) {
    .nav-group-children {
      padding-inline-start: 0;
    }

    .nav-link > :first-child,
    .nav-group > .nav-group-label {
      margin: 0 26px !important;
      padding-inline: 10px;
    }

    .nav-item-icon {
      margin-inline: 0 !important;
    }
  }

  // 👉 Content height fixed
  &.layout-content-height-fixed {
    .layout-content-wrapper {
      max-block-size: calc(var(--vh) * 100);
    }

    .layout-page-content {
      display: flex;
      overflow: hidden;

      .page-content-container {
        inline-size: 100%;

        > :first-child {
          max-block-size: 100%;
          overflow-y: auto;
        }
      }
    }
  }
}
</style>
