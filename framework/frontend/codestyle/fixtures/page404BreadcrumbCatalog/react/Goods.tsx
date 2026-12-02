import { HilosAdminPage, HilosBreadcrumb as Trail } from '@hilos/react/base'

const ProductTrail = () => {
  const crumbs = [{ page: 'parent', label: 'Shop' }]
  const trailProps = { crumbs }
  return <Trail {...trailProps} />
}

export function Goods() {
  return <ProductTrail />
}

export function Summary() {
  return <HilosAdminPage />
}
