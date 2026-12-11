interface CartRemoveButtonProps {
  readonly name: string
  readonly onRemove: () => void
}

/** Open the remove-line confirmation window for one saved cart line. */
export function CartRemoveButton({ name, onRemove }: CartRemoveButtonProps) {
  return (
    <button
      type="button"
      className="btn btn-sm btn-outline-danger"
      aria-label={`Remove ${name}`}
      data-id="shop-cart-remove-line"
      onClick={(event) => {
        event.currentTarget.focus()
        onRemove()
      }}
    >
      <i className="bi bi-trash" aria-hidden="true" />
    </button>
  )
}
